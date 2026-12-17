<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tools\Catalog;

use MediaWikiMcp\Auth\Permissions;
use MediaWikiMcp\Config\Config;
use MediaWikiMcp\Tools\Schema;
use MediaWikiMcp\Tools\ToolContext;
use MediaWikiMcp\Tools\ToolError;
use MediaWikiMcp\Tools\ToolRegistry;

/** Reading, previewing and editing single pages. */
final class PageTools extends ToolGroup
{
    private const CAT = 'pages';

    public function __construct(private readonly Config $config, private readonly int $max)
    {
    }

    public function register(ToolRegistry $r): void
    {
        $title = Schema::title();
        $maxText = $this->config->int('limits.max_text_chars', 120000);
        $text = Schema::text($maxText, 'Wikitext.');
        $page = ['title' => $title];
        $existing = $page + ['revision' => Schema::revision()];
        $why = ['reason' => Schema::reason()];
        $chunk = Schema::out(['title' => ['type' => 'string'], 'text' => ['type' => 'string'],
            'part' => ['type' => 'integer'], 'parts' => ['type' => 'integer']]);
        $write = Schema::out(['result' => ['type' => 'string'], 'title' => ['type' => 'string'],
            'pageid' => ['type' => 'integer'], 'newrevid' => ['type' => 'integer']]);

        $this->tool(
            $r,
            self::CAT,
            'fetch',
            'Read page',
            'Read wikitext by exact title. Use part for subsequent chunks up to metadata.parts.',
            ['id' => Schema::title(300), 'part' => Schema::part()],
            ['id'],
            $this->fetch(...),
            Permissions::READ,
            ['legacy' => true,
            'output' => Schema::out(['id' => ['type' => 'string'], 'title' => ['type' => 'string'], 'text' => ['type' => 'string'],
            'url' => ['type' => 'string'],
            'metadata' => ['type' => 'object']])]
        );

        $this->tool(
            $r,
            self::CAT,
            'list-pages',
            'List pages',
            'List pages by title prefix and namespace (default 0). Filter redirects with all, only or exclude.' . self::MORE,
            ['namespace' => Schema::namespace(), 'prefix' => $title,
                'redirect' => Schema::enum(['all', 'only', 'exclude'])] + $this->paging($this->max),
            [],
            $this->listPages(...),
            Permissions::READ,
            ['legacy' => true, 'output' => Schema::listOut()]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-page-info',
            'Page information',
            'Return metadata of a page: existence, IDs, current revision, size, content model, protection, redirect status and last edit.',
            $page,
            ['title'],
            $this->info(...),
            Permissions::READ,
            ['output' => Schema::out(['title' => ['type' => 'string'],
            'exists' => ['type' => 'boolean'],
            'revision' => ['type' => ['integer',
            'null']],
            'protection' => ['type' => 'array']])]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-page-sections',
            'Page sections',
            'List the sections of a page (index, level, heading, anchor). Use the index with get-page-section or update-page-section.',
            $page,
            ['title'],
            $this->sections(...),
            Permissions::READ,
            ['output' => Schema::out(['title' => ['type' => 'string'],
            'revision' => ['type' => 'integer'],
            'sections' => ['type' => 'array']])]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-page-section',
            'Read section',
            'Read the wikitext of one section (0 = lead). Use part for long sections.',
            $page + ['section' => Schema::int(0, 10000), 'part' => Schema::part()],
            ['title', 'section'],
            $this->section(...),
            Permissions::READ,
            ['output' => $chunk]
        );

        $this->tool(
            $r,
            self::CAT,
            'preview-edit',
            'Preview edit',
            'Show the diff that new wikitext would produce, without saving. With section, text replaces only that section.',
            $page + ['text' => Schema::text($maxText, 'Proposed wikitext.', 0), 'section' => Schema::int(0, 10000), 'part' => Schema::part()],
            ['title', 'text'],
            $this->preview(...),
            Permissions::READ,
            ['output' => Schema::out(['diff' => ['type' => 'string'],
            'changed' => ['type' => 'boolean'],
            'baseRevision' => ['type' => ['integer',
            'null']]])]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-random-page',
            'Random pages',
            'Return random pages from a namespace (default 0), excluding redirects unless requested.',
            ['namespace' => Schema::namespace(), 'count' => Schema::int(1, 20), 'includeRedirects' => Schema::bool()],
            [],
            $this->random(...),
            Permissions::READ,
            ['output' => Schema::listOut()]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-related-pages',
            'Related pages',
            'Find pages related to a page: CirrusSearch morelike when available, otherwise pages sharing categories.',
            $page + ['limit' => Schema::limit(20, 10)],
            ['title'],
            $this->related(...),
            Permissions::READ,
            ['output' => Schema::listOut(['method' => ['type' => 'string']])]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-page-links',
            'Internal links',
            'List internal links on a page, optionally in one namespace.' . self::MORE,
            $page + ['namespace' => Schema::namespace()] + $this->paging($this->max),
            ['title'],
            fn (array $a, ToolContext $c) => $this->propList($a, $c, 'links', 'pl', $a['namespace'] ?? null),
            Permissions::READ,
            ['output' => Schema::listOut()]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-external-links',
            'External links',
            'List external URLs linked from a page.' . self::MORE,
            $page + $this->paging($this->max),
            ['title'],
            fn (array $a, ToolContext $c) => $this->propList($a, $c, 'extlinks', 'el'),
            Permissions::READ,
            ['output' => Schema::listOut()]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-backlinks',
            'Backlinks',
            'List pages linking directly to a title, including missing titles.' . self::MORE,
            $page + $this->paging($this->max),
            ['title'],
            $this->backlinks(...),
            Permissions::READ,
            ['legacy' => true, 'output' => Schema::listOut()]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-redirects',
            'Redirects to page',
            'List redirects pointing to a page.' . self::MORE,
            $page + $this->paging($this->max),
            ['title'],
            fn (array $a, ToolContext $c) => $this->propList($a, $c, 'redirects', 'rd'),
            Permissions::READ,
            ['output' => Schema::listOut()]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-subpages',
            'Subpages',
            'List subpages (Title/...) of a page in the same namespace.' . self::MORE,
            $page + $this->paging($this->max),
            ['title'],
            $this->subpages(...),
            Permissions::READ,
            ['output' => Schema::listOut()]
        );

        // Write tools (1.0.0 names and semantics preserved).
        $this->tool(
            $r,
            self::CAT,
            'create-page',
            'Create page',
            'Create a new page in an allowed namespace (main by default) using wikitext.',
            $page + ['text' => $text] + $why,
            ['title', 'text', 'reason'],
            $this->create(...),
            Permissions::EDIT,
            ['legacy' => true, 'output' => $write]
        );
        $this->tool(
            $r,
            self::CAT,
            'update-page',
            'Replace page text',
            'Replace all wikitext. First read every part with fetch and supply metadata.revision.',
            $existing + ['text' => $text] + $why,
            ['title', 'revision', 'text', 'reason'],
            fn (array $a, ToolContext $c) => $this->edit($a, $c, 'text'),
            Permissions::EDIT,
            ['legacy' => true, 'destructive' => true, 'output' => $write]
        );
        $this->tool(
            $r,
            self::CAT,
            'append-page',
            'Append to page',
            'Append wikitext using metadata.revision from fetch.',
            $existing + ['text' => $text] + $why,
            ['title', 'revision', 'text', 'reason'],
            fn (array $a, ToolContext $c) => $this->edit($a, $c, 'appendtext'),
            Permissions::EDIT,
            ['legacy' => true, 'output' => $write]
        );
        $this->tool(
            $r,
            self::CAT,
            'move-page',
            'Move page',
            'Move a page and leave a redirect. Supply the revision from fetch.',
            $existing + ['destination' => $title] + $why,
            ['title', 'revision', 'destination', 'reason'],
            $this->move(...),
            Permissions::MOVE,
            ['legacy' => true, 'destructive' => true, 'output' => $write]
        );
        $this->tool(
            $r,
            self::CAT,
            'update-page-section',
            'Replace section',
            'Replace the wikitext of one section, including its heading. Use get-page-sections for the index and the current revision.',
            $existing + ['section' => Schema::int(0, 10000), 'text' => $text] + $why,
            ['title', 'revision', 'section', 'text', 'reason'],
            $this->updateSection(...),
            Permissions::EDIT,
            ['destructive' => true, 'output' => $write]
        );
        $this->tool(
            $r,
            self::CAT,
            'replace-text',
            'Find and replace',
            'Replace literal text in a page. Fails when the text is missing or the count differs from expectedCount. Replaces only the first match unless replaceAll is true.',
            $existing + ['search' => Schema::text(10000, 'Literal text to find.'), 'replace' => Schema::text(10000, 'Replacement text.', 0),
                'replaceAll' => Schema::bool(), 'caseSensitive' => Schema::bool('Default true.'), 'expectedCount' => Schema::int(1, 1000)] + $why,
            ['title', 'revision', 'search', 'replace', 'reason'],
            $this->replaceText(...),
            Permissions::EDIT,
            ['destructive' => true, 'output' => Schema::out(['replacements' => ['type' => 'integer'], 'newrevid' => ['type' => 'integer']])]
        );
    }

    private function fetch(array $a, ToolContext $c): array
    {
        $q = $c->query(['titles' => $a['id'], 'prop' => 'revisions|info', 'inprop' => 'url',
            'rvprop' => 'content|timestamp|ids', 'rvslots' => 'main', 'rvlimit' => 1]);
        $p = $q['pages'][0] ?? [];
        if (isset($p['ns'])) {
            $c->checkReadNamespace((int)$p['ns']);
        }
        $rev = $p['revisions'][0] ?? [];
        $text = $rev['slots']['main']['content'] ?? null;
        if (!is_string($text)) {
            throw new ToolError('Page missing or inaccessible to this bot.');
        }
        $chunk = $c->chunk($text, (int)($a['part'] ?? 1));
        return ['id' => $p['title'], 'title' => $p['title'], 'text' => $chunk['text'], 'url' => $p['fullurl'] ?? $c->config->api(),
            'metadata' => ['revision' => $rev['revid'] ?? null, 'timestamp' => $rev['timestamp'] ?? null,
                'part' => $chunk['part'], 'parts' => $chunk['parts']]];
    }

    private function listPages(array $a, ToolContext $c): array
    {
        $ns = (int)($a['namespace'] ?? 0);
        $c->checkReadNamespace($ns);
        $params = ['list' => 'allpages', 'aplimit' => $c->limit($a), 'apnamespace' => $ns,
            'apfilterredir' => ['all' => 'all', 'only' => 'redirects', 'exclude' => 'nonredirects'][$a['redirect'] ?? 'all']];
        if (($a['prefix'] ?? '') !== '') {
            $params['apprefix'] = $a['prefix'];
        }
        return $c->paginate($params, (string)($a['cursor'] ?? ''), static fn (array $d) => [(array)($d['query']['allpages'] ?? []), []]);
    }

    private function info(array $a, ToolContext $c): array
    {
        $q = $c->query(['titles' => $a['title'], 'prop' => 'info|revisions|pageprops', 'inprop' => 'url|protection|displaytitle',
            'rvprop' => 'ids|timestamp|user|comment|size']);
        $p = ToolContext::onePage($q);
        $c->checkReadNamespace((int)$p['ns']);
        if (isset($p['missing'])) {
            return ['title' => $p['title'], 'exists' => false, 'ns' => $p['ns'], 'revision' => null, 'protection' => array_values((array)($p['protection'] ?? []))];
        }
        $rev = $p['revisions'][0] ?? [];
        $props = array_intersect_key((array)($p['pageprops'] ?? []), array_flip(['defaultsort', 'disambiguation', 'wikibase_item', 'noindex', 'hiddencat']));
        return [
            'title' => $p['title'], 'exists' => true, 'pageid' => $p['pageid'] ?? null, 'ns' => $p['ns'],
            'revision' => $p['lastrevid'] ?? null, 'length' => $p['length'] ?? null, 'contentModel' => $p['contentmodel'] ?? null,
            'language' => $p['pagelanguage'] ?? null, 'touched' => $p['touched'] ?? null, 'url' => $p['fullurl'] ?? null,
            'displayTitle' => isset($p['displaytitle']) ? html_entity_decode(strip_tags((string)$p['displaytitle']), ENT_QUOTES | ENT_HTML5, 'UTF-8') : null,
            'redirect' => isset($p['redirect']) && $p['redirect'] !== false, 'new' => isset($p['new']) && $p['new'] !== false,
            'protection' => array_values((array)($p['protection'] ?? [])),
            'lastEdit' => ['user' => $rev['user'] ?? null, 'timestamp' => $rev['timestamp'] ?? null, 'comment' => $rev['comment'] ?? null],
            'pageProps' => (object)$props,
        ];
    }

    private function sections(array $a, ToolContext $c): array
    {
        $p = $c->existingPage($a['title']);
        $parse = $c->api->read(['action' => 'parse', 'pageid' => $p['pageid'], 'prop' => 'sections|revid'])['parse'] ?? [];
        $sections = [];
        foreach ((array)($parse['sections'] ?? []) as $s) {
            $sections[] = [
                'index' => (string)($s['index'] ?? ''),
                'level' => (int)($s['level'] ?? 0),
                'heading' => html_entity_decode(strip_tags((string)($s['line'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'anchor' => (string)($s['anchor'] ?? ''),
                'number' => (string)($s['number'] ?? ''),
                'byteOffset' => $s['byteoffset'] ?? null,
                'fromTitle' => $s['fromtitle'] ?? null,
            ];
        }
        return ['title' => $p['title'], 'revision' => (int)($parse['revid'] ?? $p['lastrevid']), 'sections' => $sections,
            'notice' => 'Sections with a non-numeric index or a different fromTitle are transcluded and cannot be edited here.'];
    }

    private function section(array $a, ToolContext $c): array
    {
        $q = $c->query(['titles' => $a['title'], 'prop' => 'revisions', 'rvprop' => 'content|ids|timestamp',
            'rvslots' => 'main', 'rvsection' => $a['section']]);
        $p = ToolContext::onePage($q);
        $c->checkReadNamespace((int)$p['ns']);
        $rev = $p['revisions'][0] ?? [];
        $text = $rev['slots']['main']['content'] ?? null;
        if (!is_string($text)) {
            throw new ToolError('Page or section missing.');
        }
        $chunk = $c->chunk($text, (int)($a['part'] ?? 1));
        return ['title' => $p['title'], 'section' => $a['section'], 'revision' => $rev['revid'] ?? null,
            'timestamp' => $rev['timestamp'] ?? null] + $chunk;
    }

    private function preview(array $a, ToolContext $c): array
    {
        $p = $c->page($a['title']);
        $exists = !isset($p['missing']) && !empty($p['lastrevid']);
        if (!$exists && isset($a['section'])) {
            throw new ToolError('The page does not exist, so it has no sections.');
        }
        $diff = $c->previewDiff($exists ? (int)$p['lastrevid'] : null, $a['text'], $a['section'] ?? null, $exists ? null : $p['title']);
        $chunk = $c->chunk($diff, (int)($a['part'] ?? 1));
        return ['title' => $p['title'], 'exists' => $exists, 'baseRevision' => $exists ? (int)$p['lastrevid'] : null,
            'changed' => trim($diff) !== '', 'diff' => $chunk['text'], 'part' => $chunk['part'], 'parts' => $chunk['parts'],
            'direction' => '- before, + after', 'notice' => 'Nothing was saved.'];
    }

    private function random(array $a, ToolContext $c): array
    {
        $ns = (int)($a['namespace'] ?? 0);
        $c->checkReadNamespace($ns);
        $q = $c->api->read(['list' => 'random', 'rnnamespace' => $ns, 'rnlimit' => (int)($a['count'] ?? 1),
            'rnfilterredir' => ($a['includeRedirects'] ?? false) ? 'all' : 'nonredirects'], false)['query'] ?? [];
        $items = array_map(
            static fn ($p) => ['title' => $p['title'] ?? '', 'ns' => $p['ns'] ?? $ns, 'pageid' => $p['id'] ?? null],
            (array)($q['random'] ?? [])
        );
        return ['items' => $items, 'nextCursor' => null];
    }

    private function related(array $a, ToolContext $c): array
    {
        $p = $c->existingPage($a['title']);
        $limit = $c->limit($a, 10);
        if ($c->api->hasExtension('CirrusSearch')) {
            $q = $c->query(['list' => 'search', 'srsearch' => 'morelike:' . $p['title'], 'srnamespace' => $p['ns'],
                'srlimit' => $limit, 'srprop' => 'size|timestamp']);
            $items = array_map(static fn ($s) => ['title' => $s['title'], 'ns' => $s['ns']], (array)($q['search'] ?? []));
            return ['method' => 'morelike', 'items' => $c->filterReadable($items), 'nextCursor' => null];
        }
        $cats = ToolContext::onePage($c->query(['pageids' => $p['pageid'], 'prop' => 'categories', 'clshow' => '!hidden', 'cllimit' => 50]))['categories'] ?? [];
        $scores = [];
        foreach (array_slice((array)$cats, 0, 5) as $cat) {
            $members = $c->query(['list' => 'categorymembers', 'cmtitle' => $cat['title'], 'cmnamespace' => $p['ns'],
                'cmtype' => 'page', 'cmlimit' => 50])['categorymembers'] ?? [];
            foreach ((array)$members as $m) {
                if (($m['title'] ?? '') === $p['title']) {
                    continue;
                }
                $scores[$m['title']] ??= ['title' => $m['title'], 'ns' => $m['ns'], 'sharedCategories' => []];
                $scores[$m['title']]['sharedCategories'][] = $cat['title'];
            }
        }
        usort($scores, static fn ($x, $y) => [count($y['sharedCategories']), $x['title']] <=> [count($x['sharedCategories']), $y['title']]);
        return ['method' => 'categories', 'items' => array_slice($c->filterReadable($scores), 0, $limit), 'nextCursor' => null];
    }

    private function propList(array $a, ToolContext $c, string $prop, string $prefix, ?int $ns = null): array
    {
        $p = $c->page($a['title']);
        if (isset($p['missing'])) {
            throw new ToolError('Page missing.');
        }
        $params = ['pageids' => $p['pageid'], 'prop' => $prop, $prefix . 'limit' => $c->limit($a)];
        if ($ns !== null) {
            $params[$prefix . 'namespace'] = $ns;
        }
        if ($prop === 'redirects') {
            $params['rdprop'] = 'pageid|title|fragment';
        }
        return $c->paginate($params, (string)($a['cursor'] ?? ''), function (array $d) use ($c, $prop): array {
            $items = (array)($d['query']['pages'][0][$prop] ?? []);
            if ($prop === 'extlinks') {
                $items = array_map(static fn ($l) => ['url' => is_array($l) ? ($l['url'] ?? $l['*'] ?? '') : (string)$l], $items);
                return [$items, []];
            }
            return [$c->filterReadable($items), []];
        }) + ['title' => $p['title']];
    }

    private function backlinks(array $a, ToolContext $c): array
    {
        return $c->paginate(
            ['list' => 'backlinks', 'bltitle' => $a['title'], 'bllimit' => $c->limit($a)],
            (string)($a['cursor'] ?? ''),
            static fn (array $d) => [$c->filterReadable((array)($d['query']['backlinks'] ?? [])), []]
        );
    }

    private function subpages(array $a, ToolContext $c): array
    {
        $p = $c->page($a['title']);
        $base = (string)$p['title'];
        if ((int)$p['ns'] !== 0 && str_contains($base, ':')) {
            $base = substr($base, strpos($base, ':') + 1);
        }
        return $c->paginate(
            ['list' => 'allpages', 'apnamespace' => $p['ns'], 'apprefix' => $base . '/', 'aplimit' => $c->limit($a)],
            (string)($a['cursor'] ?? ''),
            static fn (array $d) => [(array)($d['query']['allpages'] ?? []), []]
        ) + ['parent' => $p['title']];
    }

    private function create(array $a, ToolContext $c): array
    {
        $p = $c->page($a['title']);
        $c->checkWriteNamespace((int)$p['ns']);
        if (!isset($p['missing'])) {
            throw new ToolError('Page already exists.');
        }
        $c->requireWikiRights(Permissions::EDIT, ['createpage']);
        return $c->writeResult('edit', ['title' => $p['title'], 'createonly' => 1, 'text' => $a['text'], 'summary' => $c->reason($a)]);
    }

    /** @return array<string, mixed> Page after the revision check. */
    private function checkedPage(array $a, ToolContext $c): array
    {
        $p = $c->page($a['title']);
        $c->checkWriteNamespace((int)$p['ns']);
        if (empty($p['pageid']) || empty($p['lastrevid'])) {
            throw new ToolError('Page missing.');
        }
        if ($a['revision'] !== $p['lastrevid']) {
            throw new ToolError('Revision changed. Read the page again.');
        }
        return $p;
    }

    private function edit(array $a, ToolContext $c, string $field): array
    {
        $p = $this->checkedPage($a, $c);
        $c->requireWikiRights(Permissions::EDIT);
        return $c->writeResult('edit', ['pageid' => $p['pageid'], 'baserevid' => $p['lastrevid'], 'nocreate' => 1,
            $field => $a['text'], 'summary' => $c->reason($a)]);
    }

    private function move(array $a, ToolContext $c): array
    {
        $p = $this->checkedPage($a, $c);
        $dest = ToolContext::onePage($c->query(['titles' => $a['destination'], 'prop' => 'info'], false));
        if (!isset($dest['missing']) || !in_array((int)$dest['ns'], $c->config->array('namespaces.write'), true)) {
            throw new ToolError('Destination exists or is outside the allowed namespaces.');
        }
        $c->requireWikiRights(Permissions::MOVE);
        return $c->writeResult('move', ['fromid' => $p['pageid'], 'to' => $dest['title'], 'reason' => $c->reason($a)]);
    }

    private function updateSection(array $a, ToolContext $c): array
    {
        $p = $this->checkedPage($a, $c);
        $c->requireWikiRights(Permissions::EDIT);
        return $c->writeResult('edit', ['pageid' => $p['pageid'], 'section' => (string)$a['section'], 'text' => $a['text'],
            'baserevid' => $p['lastrevid'], 'nocreate' => 1, 'summary' => $c->reason($a)]);
    }

    private function replaceText(array $a, ToolContext $c): array
    {
        $cur = $c->currentText($a['title']);
        $c->checkWriteNamespace((int)$cur['page']['ns']);
        if ($a['revision'] !== $cur['revision']) {
            throw new ToolError('Revision changed. Read the page again.');
        }
        [$new, $count] = self::replace($cur['text'], $a['search'], $a['replace'], $a['replaceAll'] ?? false, $a['caseSensitive'] ?? true);
        if ($count === 0) {
            throw new ToolError('Text not found. Nothing changed.');
        }
        if (isset($a['expectedCount']) && $a['expectedCount'] !== $count) {
            throw new ToolError("Found $count matches, expected {$a['expectedCount']}. Nothing changed.");
        }
        if ($new === $cur['text']) {
            return ['title' => $cur['page']['title'], 'replacements' => 0, 'nochange' => true];
        }
        $r = $c->saveText($cur['page'], $cur['revision'], $cur['timestamp'], $new, $c->reason($a));
        return ['replacements' => ($a['replaceAll'] ?? false) ? $count : 1] + $r;
    }

    /**
     * Literal (never regex) replacement.
     *
     * @return array{0: string, 1: int} New text and number of matches found.
     */
    public static function replace(string $text, string $search, string $replace, bool $all, bool $caseSensitive): array
    {
        $re = '/' . preg_quote($search, '/') . '/u' . ($caseSensitive ? '' : 'i');
        $count = (int)preg_match_all($re, $text);
        if ($count === 0) {
            return [$text, 0];
        }
        $new = preg_replace_callback($re, static fn () => $replace, $text, $all ? -1 : 1);
        return [(string)$new, $count];
    }
}
