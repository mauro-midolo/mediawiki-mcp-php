<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tools;

use MediaWikiMcp\Auth\Permissions;
use MediaWikiMcp\Auth\Principal;
use MediaWikiMcp\Config\Config;
use MediaWikiMcp\Core\Json;
use MediaWikiMcp\Logging\AuditLogger;
use MediaWikiMcp\MediaWiki\ApiClient;
use MediaWikiMcp\MediaWiki\ApiException;
use MediaWikiMcp\Security\Signer;
use MediaWikiMcp\Security\Tickets;

/** Everything a tool handler needs for one call, plus shared MediaWiki helpers. */
final class ToolContext
{
    public function __construct(
        public readonly Config $config,
        public readonly ApiClient $api,
        public readonly Principal $principal,
        public readonly Signer $signer,
        public readonly Tickets $tickets,
        public readonly AuditLogger $audit,
        public readonly ToolRegistry $registry,
        public readonly string $tool,
        public readonly \Closure $clock,
    ) {
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    /**
     * action=query returning the "query" member.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function query(array $params, bool $cacheable = true): array
    {
        $data = $this->api->read(['action' => 'query'] + $params, $cacheable);
        $q = $data['query'] ?? null;
        if (!is_array($q)) {
            if (isset($params['generator']) && array_key_exists('batchcomplete', $data)) {
                return [];
            }
            if (isset($data['warnings'])) {
                throw new ToolError('Incomplete MediaWiki response. The feature may be unsupported by this MediaWiki version.');
            }
            throw new ToolError('Unexpected response. Check api.php and proxy filters.');
        }
        return $q;
    }

    /**
     * First page of a query result; throws on invalid titles.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function onePage(array $data): array
    {
        $p = $data['pages'][0] ?? null;
        if (!is_array($p) || isset($p['invalid']) || !isset($p['title'], $p['ns'])) {
            throw new ToolError('Invalid title.');
        }
        return $p;
    }

    /**
     * Page record with info and protection; checks the read namespace policy.
     *
     * @return array<string, mixed>
     */
    public function page(string $title, array $extra = []): array
    {
        $p = self::onePage($this->query(['titles' => $title, 'prop' => 'info', 'inprop' => 'protection'] + $extra, false));
        $this->checkReadNamespace((int)$p['ns']);
        return $p;
    }

    /** Existing page with a current revision. */
    public function existingPage(string $title): array
    {
        $p = $this->page($title);
        if (empty($p['pageid']) || empty($p['lastrevid'])) {
            throw new ToolError('Page or revision unavailable.');
        }
        return $p;
    }

    public function canRead(int $ns): bool
    {
        $allowed = $this->config->get('namespaces.read');
        return !is_array($allowed) || in_array($ns, $allowed, true);
    }

    public function checkReadNamespace(int $ns): void
    {
        if (!$this->canRead($ns)) {
            throw new ToolError('This namespace is not accessible through this server.');
        }
    }

    public function checkWriteNamespace(int $ns): void
    {
        if (!in_array($ns, $this->config->array('namespaces.write'), true)) {
            throw new ToolError($this->config->array('namespaces.write') === [0]
                ? 'Writes are restricted to the main namespace.'
                : 'Writes are not allowed in this namespace.');
        }
    }

    /**
     * Removes items whose namespace is not readable.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public function filterReadable(array $items): array
    {
        if (!is_array($this->config->get('namespaces.read'))) {
            return array_values($items);
        }
        return array_values(array_filter($items, fn ($i) => !is_array($i) || !isset($i['ns']) || $this->canRead((int)$i['ns'])));
    }

    /** Ensures the MediaWiki account has the rights behind an MCP permission (intersection rule). */
    public function requireWikiRights(string $permission, array $extra = []): void
    {
        $rights = $this->api->userInfo()['rights'] ?? [];
        foreach (array_merge(Permissions::WIKI_RIGHTS[$permission] ?? [], $extra) as $right) {
            if (!in_array($right, (array)$rights, true)) {
                throw new ToolError('The wiki account lacks the "' . $right . '" right.');
            }
        }
    }

    public function mainPage(): string
    {
        return str_replace('_', ' ', (string)($this->api->siteInfo()['general']['mainpage'] ?? ''));
    }

    public function limit(array $a, int $default = 20): int
    {
        return (int)($a['limit'] ?? $default);
    }

    public function reason(array $a): string
    {
        return '[Wiki MCP] ' . $a['reason'];
    }

    /**
     * Splits text into chunks of limits.chunk_chars code points (12,000 by default).
     *
     * @return array{text: string, part: int, parts: int}
     */
    public function chunk(string $text, int $part): array
    {
        $size = $this->config->int('limits.chunk_chars', 12000);
        preg_match_all('/.{1,' . $size . '}/us', $text, $m);
        $chunks = $m[0] ?: [''];
        if (!isset($chunks[$part - 1])) {
            throw new ToolError('Part not found.');
        }
        return ['text' => $chunks[$part - 1], 'part' => $part, 'parts' => count($chunks)];
    }

    /** Localised name of a namespace. */
    public function namespaceName(int $ns): string
    {
        $info = $this->api->siteInfo()['namespaces'][(string)$ns] ?? $this->api->siteInfo()['namespaces'][$ns] ?? null;
        return is_array($info) ? (string)($info['name'] ?? '') : '';
    }

    /**
     * All prefixes that denote a namespace: localised, canonical and aliases (lower-case).
     *
     * @return list<string>
     */
    public function namespacePrefixes(int $ns): array
    {
        $fallback = [6 => ['File', 'Image'], 10 => ['Template'], 14 => ['Category']][$ns] ?? [];
        $names = $fallback;
        try {
            $site = $this->api->siteInfo();
            $info = $site['namespaces'][(string)$ns] ?? $site['namespaces'][$ns] ?? [];
            foreach (['name', 'canonical'] as $k) {
                if (is_string($info[$k] ?? null) && $info[$k] !== '') {
                    $names[] = $info[$k];
                }
            }
            foreach ((array)($site['namespacealiases'] ?? []) as $alias) {
                if (is_array($alias) && ($alias['id'] ?? null) === $ns && is_string($alias['alias'] ?? null)) {
                    $names[] = $alias['alias'];
                }
            }
        } catch (ToolError) {
            // Fall back to English names when siteinfo is unavailable.
        }
        return array_values(array_unique($names));
    }

    /** Removes a namespace prefix such as "Category:" or a localised equivalent from a name. */
    public function stripNamespace(string $name, int $ns): string
    {
        $name = trim($name);
        if (!str_contains($name, ':')) {
            if ($name === '') {
                throw new ToolError('Name required.');
            }
            return $name;
        }
        $prefixes = $this->namespacePrefixes($ns);
        if ($ns === 14) {
            $prefixes[] = 'Categoria'; // 1.0.0 accepted the Italian prefix without siteinfo.
        }
        if ($ns === 6) {
            $prefixes[] = 'Immagine';
        }
        foreach ($prefixes as $prefix) {
            $re = '/^' . str_replace(' ', '[ _]', preg_quote($prefix, '/')) . '\s*:\s*/iu';
            if (preg_match($re, $name)) {
                $name = (string)preg_replace($re, '', $name, 1);
                break;
            }
        }
        $name = trim($name);
        if ($name === '') {
            throw new ToolError('Name required.');
        }
        return $name;
    }

    /** Full title in a namespace from a bare or prefixed name, using the canonical English prefix. */
    public function titleIn(string $name, int $ns): string
    {
        $prefix = [6 => 'File', 10 => 'Template', 14 => 'Category'][$ns] ?? '';
        return $prefix . ':' . $this->stripNamespace($name, $ns);
    }

    /**
     * Runs a paginated MediaWiki query with a signed, filter-bound cursor.
     *
     * @param array<string, mixed> $params
     * @param \Closure(array<string, mixed>, array<string, mixed>): array{0: list<mixed>, 1: array<string, mixed>} $extract
     *        receives the full response and the continuation, returns items and extra fields.
     * @return array<string, mixed>
     */
    public function paginate(array $params, string $cursor, \Closure $extract, array $fingerprintExtra = []): array
    {
        $params = ['action' => 'query'] + $params;
        $fingerprint = hash('sha256', Json::encode([$this->tool, $params, $fingerprintExtra]));
        $next = $this->decodeCursor($fingerprint, $cursor);
        $data = $this->api->read($params + $next);
        if (isset($data['warnings']) && !isset($data['query']) && !isset($data['continue'])) {
            throw new ToolError('Incomplete MediaWiki response.');
        }
        $continuation = is_array($data['continue'] ?? null) ? $data['continue'] : [];
        [$items, $extra] = $extract($data, $continuation);
        if (array_key_exists('__continue', $extra)) {
            $continuation = is_array($extra['__continue']) ? $extra['__continue'] : [];
            unset($extra['__continue']);
        }
        return $extra + ['items' => array_values($items), 'nextCursor' => $this->encodeCursor($fingerprint, $continuation)];
    }

    /** @param array<string, mixed> $continuation */
    public function encodeCursor(string $fingerprint, array $continuation): ?string
    {
        if ($continuation === []) {
            return null;
        }
        $data = rtrim(strtr(base64_encode(Json::encode($continuation)), '+/', '-_'), '=');
        return $data . '.' . $this->signer->sign('cursor', [$fingerprint, $data]);
    }

    /** @return array<string, mixed> */
    public function decodeCursor(string $fingerprint, string $cursor): array
    {
        if ($cursor === '') {
            return [];
        }
        [$data, $signature] = array_pad(explode('.', $cursor, 2), 2, '');
        if (!$this->signer->verify('cursor', [$fingerprint, $data], $signature)) {
            throw new ToolError('Invalid cursor or changed filters.');
        }
        $fields = json_decode((string)base64_decode(strtr($data, '-_', '+/'), true), true);
        if (!is_array($fields)) {
            throw new ToolError('Invalid cursor.');
        }
        foreach ($fields as $k => $v) {
            if (!is_string($k) || !preg_match('/^[a-z]+$/D', $k) || !is_scalar($v)) {
                throw new ToolError('Invalid cursor.');
            }
        }
        return $fields;
    }

    /**
     * Runs a Special-page report (list=querypage).
     *
     * @return array<string, mixed>
     */
    public function report(string $page, array $a): array
    {
        return $this->paginate(
            ['list' => 'querypage', 'qppage' => $page, 'qplimit' => $this->limit($a)],
            (string)($a['cursor'] ?? ''),
            function (array $data): array {
                $qp = $data['query']['querypage'] ?? [];
                if (!isset($qp['name']) || !empty($qp['disabled'])) {
                    throw new ToolError('MediaWiki report disabled.');
                }
                $items = array_map(
                    static fn ($v) => array_intersect_key((array)$v, array_flip(['ns', 'title', 'value', 'timestamp'])),
                    (array)($qp['results'] ?? [])
                );
                return [$this->filterReadable($items), ['report' => $qp['name'], 'cached' => $qp['cached'] ?? false,
                    'cachedAt' => $qp['cachedtimestamp'] ?? null]];
            }
        );
    }

    /**
     * Converts the HTML table returned by action=compare into "- / + / @@" lines.
     */
    public static function diffToText(string $html): string
    {
        $lines = [];
        foreach (explode('</td>', $html) as $cell) {
            if (str_contains($cell, 'mw-diff-left-')) {
                continue;
            }
            if (!preg_match('/<td[^>]*class="[^"]*diff-(deletedline|addedline|lineno)\b[^"]*"[^>]*>/i', $cell, $m)) {
                continue;
            }
            $value = html_entity_decode(strip_tags(explode($m[0], $cell, 2)[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $lines[] = match ($m[1]) {
                'deletedline' => '- ',
                'addedline' => '+ ',
                default => '@@ ',
            } . $value;
        }
        $diff = implode("\n", $lines);
        if ($html !== '' && $lines === []) {
            $diff = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return $diff;
    }

    /** Diff between the current revision of a page (or empty text) and proposed wikitext. */
    public function previewDiff(?int $fromRevision, string $newText, ?int $section = null, ?string $title = null): string
    {
        $params = ['action' => 'compare', 'prop' => 'diff', 'toslots' => 'main', 'totext-main' => $newText,
            'tocontentmodel-main' => 'wikitext'];
        if ($fromRevision !== null) {
            $params['fromrev'] = $fromRevision;
        } else {
            $params += ['fromslots' => 'main', 'fromtext-main' => '', 'fromcontentmodel-main' => 'wikitext'];
        }
        if ($section !== null && $fromRevision !== null) {
            $params['torev'] = $fromRevision;
            $params['tosection-main'] = (string)$section;
        } elseif ($title !== null && $fromRevision === null) {
            $params['totitle'] = $title;
        }
        try {
            $c = $this->api->read($params)['compare'] ?? [];
        } catch (ApiException $e) {
            if ($e->isUnsupported()) {
                throw new ToolError('Previews need MediaWiki 1.32 or later (action=compare with slots).');
            }
            throw $e;
        }
        return self::diffToText((string)($c['body'] ?? ''));
    }

    /**
     * Current wikitext of a page with revision metadata.
     *
     * @return array{page: array<string, mixed>, text: string, revision: int, timestamp: string}
     */
    public function currentText(string $title): array
    {
        $q = $this->query(['titles' => $title, 'prop' => 'info|revisions', 'inprop' => 'protection',
            'rvprop' => 'content|ids|timestamp', 'rvslots' => 'main'], false);
        $p = self::onePage($q);
        $this->checkReadNamespace((int)$p['ns']);
        $rev = $p['revisions'][0] ?? [];
        $text = $rev['slots']['main']['content'] ?? null;
        if (!is_string($text) || empty($p['pageid'])) {
            throw new ToolError('Page missing or inaccessible to this bot.');
        }
        return ['page' => $p, 'text' => $text, 'revision' => (int)($rev['revid'] ?? 0), 'timestamp' => (string)($rev['timestamp'] ?? '')];
    }

    /**
     * Saves wikitext with edit-conflict protection (baserevid + basetimestamp).
     *
     * @param array<string, mixed> $page
     * @return array<string, mixed>
     */
    public function saveText(array $page, int $baseRevision, string $baseTimestamp, string $text, string $summary): array
    {
        $this->checkWriteNamespace((int)$page['ns']);
        $this->requireWikiRights(Permissions::EDIT);
        $params = ['pageid' => $page['pageid'], 'text' => $text, 'summary' => $summary, 'baserevid' => $baseRevision,
            'nocreate' => 1, 'md5' => md5($text)];
        if ($baseTimestamp !== '') {
            $params['basetimestamp'] = $baseTimestamp;
        }
        return $this->writeResult('edit', $params);
    }

    /**
     * Performs a write action and returns the safe subset of the result.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function writeResult(string $action, array $params): array
    {
        $r = $this->api->write($action, $params);
        $out = $r[$action] ?? null;
        if (!is_array($out) || (in_array($action, ['upload', 'edit'], true) && ($out['result'] ?? null) !== 'Success')) {
            throw new ToolError('Unconfirmed operation or MediaWiki warning. Inspect the wiki before retrying.');
        }
        $this->audit->log('write', ['principal' => $this->principal->id(), 'tool' => $this->tool, 'action' => $action,
            'title' => $out['title'] ?? ($params['title'] ?? null), 'pageid' => $out['pageid'] ?? ($params['pageid'] ?? null),
            'newrevid' => $out['newrevid'] ?? null]);
        return array_intersect_key($out, array_flip(['result', 'title', 'pageid', 'oldrevid', 'newrevid', 'logid', 'from', 'to', 'filename', 'nochange']));
    }
}
