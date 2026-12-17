<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tests\Support;

use MediaWikiMcp\MediaWiki\HttpResult;
use MediaWikiMcp\MediaWiki\HttpTransport;

/**
 * In-memory simulation of the MediaWiki Action API (formatversion=2).
 *
 * Only synthetic data. Implements the subset used by the server with
 * realistic shapes, continuation, login, CSRF tokens, edit conflicts and
 * failure injection. Namespace names are localised (Italian) to exercise
 * prefix handling: 14 = "Categoria" (canonical "Category").
 */
final class MockWiki implements HttpTransport
{
    public const BOT_USER = 'ExampleBot@MCP';
    public const BOT_PASSWORD = 'mock-password';
    public const ACCOUNT = 'ExampleBot';

    /** @var array<string, array<string, mixed>> title => page */
    public array $pages = [];
    /** @var array<int, array{title: string, text: string, timestamp: string, user: string, comment: string, size: int}> */
    public array $revisions = [];
    /** @var array<string, array<string, mixed>> file name => info */
    public array $files = [];
    /** @var list<array<string, mixed>> */
    public array $log = [];
    /** @var list<array<string, string|array>> */
    public array $requests = [];
    public array $rights = ['read', 'edit', 'createpage', 'move', 'upload', 'delete'];
    public bool $loggedIn = false;
    public int $logins = 0;
    public int $nextPageId = 100;
    public int $nextRevId = 1000;
    public array $extensions = [];
    public string $version = 'MediaWiki 1.43.1';
    /** @var list<string> Queue of injected failures: maxlag, http503, timeout, http500. */
    public array $failures = [];
    public array $disabledReports = [];
    public string $imagesBase = 'https://wiki.example.org/images/';
    public ?string $requireBearer = null;

    public function __construct()
    {
        $this->seed();
    }

    private function seed(): void
    {
        $this->createPage('Home', "Welcome. See [[Caffè]] and [[Missing page]].\n[[Categoria:Portali]]", 'Admin');
        $this->createPage('Caffè', "== Storia ==\nIl caffè è una bevanda.\n== Preparazione ==\nCon la moka. Vedi [[Home]] e [[Assente]].\n[https://example.org/coffee Sito]\n{{Infobox|name=Caffè}}\n[[Categoria:Bevande]]\n[[Category:Calde|Caffe]]", 'Alice');
        $this->editPage('Caffè', fn ($t) => $t . "\nAggiunta.", 'Bob', 'second');
        $this->createPage('Tè', "Il tè è una bevanda.\n[[Categoria:Bevande]]", 'Alice');
        $this->createPage('Protetta', 'Protected text', 'Admin');
        $this->pages['Protetta']['protection'] = [['type' => 'edit', 'level' => 'sysop', 'expiry' => 'infinity']];
        $this->createPage('Caffè/Storia', 'Subpage', 'Alice');
        $this->createPage('Espresso', "#REDIRECT [[Caffè]]", 'Alice');
        $this->createPage('Template:Infobox', "<table>{{{name}}}</table><noinclude>Doc</noinclude>", 'Alice');
        $this->createPage('Categoria:Bevande', "Drinks.\n[[Categoria:Cibo]]", 'Alice');
        $this->createPage('Categoria:Calde', "Hot.\n[[Categoria:Bevande]]", 'Alice');
        $this->createPage('Categoria:Vuota', 'Empty category', 'Alice');
        $this->createPage('Utente:Alice', 'User page', 'Alice');
        $this->createPage('Privata', 'Secret', 'Admin');
        $this->createPage('File:Logo.png', 'Logo description', 'Alice');
        $png = "\x89PNG\r\n\x1a\n" . str_repeat("\0", 32);
        $this->files['Logo.png'] = ['size' => strlen($png), 'mime' => 'image/png', 'sha1' => sha1($png), 'bytes' => $png,
            'url' => $this->imagesBase . 'a/ab/Logo.png', 'timestamp' => '2026-01-01T00:00:00Z', 'user' => 'Alice', 'mediatype' => 'BITMAP'];
        $this->files['External.pdf'] = ['size' => 10, 'mime' => 'application/pdf', 'sha1' => sha1('x'), 'bytes' => '',
            'url' => 'https://cdn.example.net/External.pdf', 'timestamp' => '2026-01-01T00:00:00Z', 'user' => 'Alice', 'mediatype' => 'OFFICE'];
        $this->createPage('File:External.pdf', 'External', 'Alice');
    }

    // ---- Data helpers ---------------------------------------------------

    public static function normalise(string $title): string
    {
        $title = trim(str_replace('_', ' ', $title));
        if (preg_match('/^(Category|Categoria|File|Image|Immagine|Template|User|Utente|Talk|Discussione)\s*:\s*(.*)$/iu', $title, $m)) {
            $prefix = ['category' => 'Categoria', 'categoria' => 'Categoria', 'file' => 'File', 'image' => 'File', 'immagine' => 'File',
                'template' => 'Template', 'user' => 'Utente', 'utente' => 'Utente', 'talk' => 'Discussione', 'discussione' => 'Discussione'][mb_strtolower($m[1])];
            $rest = $m[2];
            return $prefix . ':' . mb_strtoupper(mb_substr($rest, 0, 1)) . mb_substr($rest, 1);
        }
        return mb_strtoupper(mb_substr($title, 0, 1)) . mb_substr($title, 1);
    }

    public static function ns(string $title): int
    {
        $prefix = str_contains($title, ':') ? explode(':', $title, 2)[0] : '';
        return ['Discussione' => 1, 'Utente' => 2, 'File' => 6, 'Template' => 10, 'Categoria' => 14][$prefix] ?? 0;
    }

    public function createPage(string $title, string $text, string $user = 'ExampleBot', string $comment = 'create'): array
    {
        $title = self::normalise($title);
        $rev = $this->addRevision($title, $text, $user, $comment);
        $this->pages[$title] = ['pageid' => $this->nextPageId++, 'title' => $title, 'ns' => self::ns($title), 'revs' => [$rev],
            'protection' => [], 'contentmodel' => 'wikitext', 'created' => $this->revisions[$rev]['timestamp']];
        return $this->pages[$title];
    }

    public function editPage(string $title, \Closure $change, string $user = 'ExampleBot', string $comment = 'edit'): int
    {
        $title = self::normalise($title);
        $rev = $this->addRevision($title, $change($this->text($title)), $user, $comment);
        $this->pages[$title]['revs'][] = $rev;
        return $rev;
    }

    private function addRevision(string $title, string $text, string $user, string $comment): int
    {
        $id = $this->nextRevId++;
        $this->revisions[$id] = ['title' => $title, 'text' => $text, 'user' => $user, 'comment' => $comment, 'size' => strlen($text),
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z', 1767225600 + $id * 60)];
        return $id;
    }

    public function text(string $title): string
    {
        $p = $this->pages[self::normalise($title)];
        return $this->revisions[end($p['revs'])]['text'];
    }

    public function lastRev(string $title): int
    {
        $p = $this->pages[self::normalise($title)];
        return end($p['revs']);
    }

    /** @return list<string> Category titles linked from wikitext. */
    public function categoriesOf(string $title): array
    {
        preg_match_all('/\[\[\s*(?:Category|Categoria)\s*:\s*([^|\]]+)/iu', $this->text($title), $m);
        return array_values(array_unique(array_map(static fn ($c) => 'Categoria:' . self::normalise(trim($c)), $m[1])));
    }

    /** @return list<string> */
    public function linksOf(string $title): array
    {
        preg_match_all('/\[\[([^|\]:]+)(?:\|[^\]]*)?\]\]/u', $this->text($title), $m);
        return array_values(array_unique(array_map(static fn ($l) => self::normalise($l), $m[1])));
    }

    private function isRedirect(string $title): ?string
    {
        return preg_match('/^#REDIRECT\s*\[\[([^\]]+)\]\]/i', $this->text($title), $m) ? self::normalise($m[1]) : null;
    }

    // ---- Transport ------------------------------------------------------

    public function send(string $method, string $url, array $headers = [], string|array $body = ''): HttpResult
    {
        if ($this->failures) {
            $f = array_shift($this->failures);
            if ($f === 'timeout') {
                return new HttpResult(0, '', [], HttpResult::ERR_TIMEOUT, 28);
            }
            if ($f === 'http503') {
                return new HttpResult(503, 'busy', ['retry-after' => '1']);
            }
            if ($f === 'toolarge') {
                return new HttpResult(200, '', [], HttpResult::ERR_TOO_LARGE, 23);
            }
            if ($f === 'http500') {
                return new HttpResult(500, 'error');
            }
            if ($f === 'maxlag') {
                return $this->json(['error' => ['code' => 'maxlag', 'info' => 'lagged', 'lag' => 7]], ['retry-after' => '2']);
            }
        }
        if (str_starts_with($url, $this->imagesBase) || str_starts_with($url, 'https://cdn.example.net/')) {
            foreach ($this->files as $f) {
                if ($f['url'] === $url) {
                    return new HttpResult(200, $f['bytes']);
                }
            }
            return new HttpResult(404, '');
        }
        if ($this->requireBearer !== null && ($headers['Authorization'] ?? '') !== 'Bearer ' . $this->requireBearer) {
            return $this->json(['error' => ['code' => 'mwoauth-invalid-authorization']]);
        }
        $q = [];
        if ($method === 'GET') {
            parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        } elseif (is_array($body)) {
            $q = $body;
        } else {
            parse_str($body, $q);
        }
        $this->requests[] = ['method' => $method] + $q;
        if (($q['format'] ?? '') !== 'json' || ($q['formatversion'] ?? '') !== '2') {
            return $this->json(['error' => ['code' => 'badformat']]);
        }
        try {
            return $this->json($this->dispatch($q, $method));
        } catch (ApiError $e) {
            return $this->json(['error' => ['code' => $e->getMessage(), 'info' => 'mock']]);
        }
    }

    private function json(array $data, array $headers = []): HttpResult
    {
        return new HttpResult(200, (string)json_encode($data), $headers);
    }

    private function dispatch(array $q, string $method): array
    {
        $action = $q['action'] ?? '';
        if ($action === 'login') {
            if ($method !== 'POST') {
                throw new ApiError('mustbeposted');
            }
            $ok = ($q['lgname'] ?? '') === self::BOT_USER && ($q['lgpassword'] ?? '') === self::BOT_PASSWORD && ($q['lgtoken'] ?? '') === 'login+\\';
            $this->loggedIn = $ok;
            $this->logins += $ok ? 1 : 0;
            return ['login' => ['result' => $ok ? 'Success' : 'Failed', 'lgusername' => self::ACCOUNT]];
        }
        if (($q['assert'] ?? '') === 'user' && !$this->loggedIn && $this->requireBearer === null) {
            throw new ApiError('assertuserfailed');
        }
        if (in_array($action, ['edit', 'move', 'delete', 'upload'], true)) {
            if ($method !== 'POST') {
                throw new ApiError('mustbeposted');
            }
            if (($q['token'] ?? '') !== 'csrf+\\') {
                throw new ApiError('badtoken');
            }
            return $this->{$action}($q);
        }
        return match ($action) {
            'query' => $this->query($q),
            'compare' => $this->compare($q),
            'parse' => $this->parse($q),
            'expandtemplates' => ['expandtemplates' => ['wikitext' => preg_replace('/\{\{([^}|]+)\|?[^}]*\}\}/', 'EXPANDED($1)', (string)$q['text'])]],
            'templatedata' => $this->templateData($q),
            default => throw new ApiError('unknown_action'),
        };
    }

    // ---- action=query -------------------------------------------------

    private function query(array $q): array
    {
        $out = ['batchcomplete' => true];
        $query = [];
        foreach (explode('|', (string)($q['meta'] ?? '')) as $meta) {
            match ($meta) {
                'tokens' => $query['tokens'] = ($q['type'] ?? 'csrf') === 'login' ? ['logintoken' => 'login+\\'] : ['csrftoken' => $this->loggedIn || $this->requireBearer ? 'csrf+\\' : '+\\'],
                'userinfo' => $query['userinfo'] = $this->loggedIn || $this->requireBearer
                    ? ['id' => 5, 'name' => self::ACCOUNT, 'rights' => $this->rights, 'groups' => ['bot']]
                    : ['id' => 0, 'name' => '127.0.0.1', 'anon' => true, 'rights' => ['read']],
                'siteinfo' => $query += $this->siteinfo($q),
                default => null,
            };
        }
        if (isset($q['list'])) {
            [$items, $cont] = $this->listModule($q);
            $query[$q['list']] = $items;
            if ($q['list'] === 'search') {
                $query['searchinfo'] = ['totalhits' => count($items)];
            }
            if ($cont) {
                $out['continue'] = $cont;
            }
        }
        if (isset($q['generator'])) {
            [$titles, $cont] = $this->generator($q);
            if ($titles === []) {
                return $out;
            }
            $q['titles'] = implode('|', $titles);
            unset($q['pageids']);
            if ($cont) {
                $out['continue'] = $cont;
            }
        }
        if (isset($q['titles']) || isset($q['pageids']) || isset($q['revids'])) {
            [$pages, $extra, $cont] = $this->pagesModule($q);
            $query += $extra;
            $query['pages'] = $pages;
            if ($cont) {
                $out['continue'] = $cont;
            }
        }
        if ($query !== []) {
            $out['query'] = $query;
        }
        return $out;
    }

    private function siteinfo(array $q): array
    {
        $props = explode('|', (string)($q['siprop'] ?? 'general'));
        $r = [];
        if (in_array('general', $props, true)) {
            $r['general'] = ['sitename' => 'Wiki di prova', 'mainpage' => 'Home', 'generator' => $this->version, 'lang' => 'it',
                'base' => 'https://wiki.example.org/wiki/Home'];
        }
        if (in_array('namespaces', $props, true)) {
            $r['namespaces'] = [
                '0' => ['id' => 0, 'name' => '', 'content' => true], '1' => ['id' => 1, 'name' => 'Discussione', 'canonical' => 'Talk'],
                '2' => ['id' => 2, 'name' => 'Utente', 'canonical' => 'User'], '6' => ['id' => 6, 'name' => 'File', 'canonical' => 'File'],
                '10' => ['id' => 10, 'name' => 'Template', 'canonical' => 'Template'], '14' => ['id' => 14, 'name' => 'Categoria', 'canonical' => 'Category'],
            ];
        }
        if (in_array('namespacealiases', $props, true)) {
            $r['namespacealiases'] = [['id' => 6, 'alias' => 'Immagine'], ['id' => 6, 'alias' => 'Image']];
        }
        if (in_array('extensions', $props, true)) {
            $r['extensions'] = array_map(static fn ($e) => ['name' => $e, 'type' => 'other'], $this->extensions);
        }
        if (in_array('statistics', $props, true)) {
            $r['statistics'] = ['pages' => count($this->pages), 'articles' => 4, 'edits' => count($this->revisions), 'images' => count($this->files),
                'users' => 3, 'activeusers' => 2, 'admins' => 1, 'jobs' => 0];
        }
        return $r;
    }

    /** Applies limit/offset continuation. @return array{0: list<mixed>, 1: array<string, string>} */
    private function slice(array $items, array $q, string $prefix): array
    {
        $limit = max(1, (int)($q[$prefix . 'limit'] ?? 10));
        $offset = (int)($q[$prefix . 'continue'] ?? 0);
        $page = array_slice(array_values($items), $offset, $limit);
        $cont = $offset + $limit < count($items) ? ['continue' => '-||', $prefix . 'continue' => (string)($offset + $limit)] : [];
        return [$page, $cont];
    }

    private function pageRef(string $title): array
    {
        return ['pageid' => $this->pages[$title]['pageid'], 'ns' => $this->pages[$title]['ns'], 'title' => $title];
    }

    private function listModule(array $q): array
    {
        $titles = array_keys($this->pages);
        sort($titles);
        switch ($q['list']) {
            case 'allpages':
                $ns = (int)($q['apnamespace'] ?? 0);
                $items = array_filter($titles, fn ($t) => $this->pages[$t]['ns'] === $ns
                    && (!isset($q['apprefix']) || str_starts_with($ns === 0 ? $t : explode(':', $t, 2)[1], $q['apprefix']))
                    && match ($q['apfilterredir'] ?? 'all') {
                        'redirects' => $this->isRedirect($t) !== null,
                        'nonredirects' => $this->isRedirect($t) === null,
                        default => true,
                    });
                return $this->slice(array_map(fn ($t) => $this->pageRef($t), $items), $q, 'ap');
            case 'allcategories':
                $cats = [];
                foreach ($titles as $t) {
                    foreach ($this->categoriesOf($t) as $c) {
                        $cats[$c] = ($cats[$c] ?? 0) + 1;
                    }
                }
                ksort($cats);
                $items = [];
                foreach ($cats as $c => $n) {
                    $name = explode(':', $c, 2)[1];
                    if (!isset($q['acprefix']) || str_starts_with($name, $q['acprefix'])) {
                        $items[] = ['category' => $name, 'size' => $n, 'pages' => $n, 'files' => 0, 'subcats' => 0, 'hidden' => false];
                    }
                }
                return $this->slice($items, $q, 'ac');
            case 'categorymembers':
                $cat = self::normalise((string)$q['cmtitle']);
                $items = [];
                foreach ($titles as $t) {
                    if (in_array($cat, $this->categoriesOf($t), true)) {
                        $type = $this->pages[$t]['ns'] === 14 ? 'subcat' : ($this->pages[$t]['ns'] === 6 ? 'file' : 'page');
                        if (isset($q['cmtype']) && !in_array($type, explode('|', $q['cmtype']), true)) {
                            continue;
                        }
                        if (isset($q['cmnamespace']) && $this->pages[$t]['ns'] !== (int)$q['cmnamespace']) {
                            continue;
                        }
                        $items[] = $this->pageRef($t) + ['type' => $type];
                    }
                }
                return $this->slice($items, $q, 'cm');
            case 'backlinks':
                $target = self::normalise((string)$q['bltitle']);
                $items = array_filter($titles, fn ($t) => in_array($target, $this->linksOf($t), true));
                return $this->slice(array_map(fn ($t) => $this->pageRef($t), $items), $q, 'bl');
            case 'embeddedin':
                $tpl = self::normalise((string)$q['eititle']);
                $name = explode(':', $tpl, 2)[1] ?? $tpl;
                $items = array_filter($titles, fn ($t) => str_contains($this->text($t), '{{' . $name));
                return $this->slice(array_map(fn ($t) => $this->pageRef($t), $items), $q, 'ei');
            case 'querypage':
                $report = (string)$q['qppage'];
                if (
                    !in_array($report, ['Lonelypages', 'Wantedpages', 'Shortpages', 'Longpages', 'DoubleRedirects', 'BrokenRedirects',
                    'Deadendpages', 'Unusedcategories', 'Uncategorizedpages', 'Uncategorizedcategories', 'Uncategorizedimages',
                    'Uncategorizedtemplates', 'Unusedimages', 'Wantedcategories'], true)
                ) {
                    throw new ApiError('badvalue');
                }
                if (in_array($report, $this->disabledReports, true)) {
                    return [['name' => $report, 'disabled' => true, 'results' => []], []];
                }
                $results = array_map(
                    fn ($t) => ['ns' => $this->pages[$t]['ns'], 'title' => $t, 'value' => strlen($this->text($t))],
                    array_filter($titles, fn ($t) => $this->pages[$t]['ns'] === 0)
                );
                [$page, $cont] = $this->slice($results, $q, 'qp');
                if ($cont) {
                    $cont = ['continue' => '-||', 'qpoffset' => $cont['qpcontinue']];
                }
                if (isset($q['qpoffset'])) {
                    $page = array_slice(array_values($results), (int)$q['qpoffset'], (int)$q['qplimit']);
                }
                return [['name' => $report, 'cached' => true, 'cachedtimestamp' => '2026-12-01T00:00:00Z', 'results' => $page], $cont];
            case 'search':
                if (isset($q['srsort']) && !in_array('CirrusSearch', $this->extensions, true)) {
                    throw new ApiError('unrecognizedparams');
                }
                $needle = mb_strtolower(trim(preg_replace('/\b(?:incategory|intitle|morelike):("[^"]*"|\S+)/', '', (string)$q['srsearch']) ?? '', ' "'));
                $nss = array_map('intval', explode('|', (string)($q['srnamespace'] ?? '0')));
                $items = [];
                foreach ($titles as $t) {
                    if (!in_array($this->pages[$t]['ns'], $nss, true)) {
                        continue;
                    }
                    $hay = mb_strtolower(($q['srwhat'] ?? 'text') === 'title' ? $t : $t . ' ' . $this->text($t));
                    if ($needle === '' || str_contains($hay, $needle)) {
                        $items[] = $this->pageRef($t) + ['size' => strlen($this->text($t)), 'wordcount' => 3,
                            'timestamp' => '2026-01-01T00:00:00Z', 'snippet' => 'Il <span class="searchmatch">' . htmlspecialchars($needle) . '</span> &amp; altro'];
                    }
                }
                return $this->slice($items, $q, 'sr');
            case 'random':
                $ns = (int)($q['rnnamespace'] ?? 0);
                $items = array_values(array_filter($titles, fn ($t) => $this->pages[$t]['ns'] === $ns && $this->isRedirect($t) === null));
                return [array_map(fn ($t) => ['id' => $this->pages[$t]['pageid'], 'ns' => $ns, 'title' => $t], array_slice($items, 0, (int)$q['rnlimit'])), []];
            case 'usercontribs':
                $items = [];
                foreach (array_reverse($this->revisions, true) as $id => $r) {
                    if ($r['user'] === $q['ucuser'] && isset($this->pages[$r['title']])) {
                        $first = $this->pages[$r['title']]['revs'][0] === $id;
                        if (($q['ucshow'] ?? '') === 'new' && !$first) {
                            continue;
                        }
                        $items[] = $this->pageRef($r['title']) + ['revid' => $id, 'timestamp' => $r['timestamp'], 'comment' => $r['comment'],
                            'size' => $r['size'], 'new' => $first];
                    }
                }
                return $this->slice($items, $q, 'uc');
            case 'recentchanges':
                $items = [];
                foreach (array_reverse($this->revisions, true) as $id => $r) {
                    if (isset($this->pages[$r['title']]) && $this->pages[$r['title']]['ns'] === (int)($q['rcnamespace'] ?? 0)) {
                        $items[] = ['type' => 'edit', 'title' => $r['title'], 'ns' => self::ns($r['title']), 'revid' => $id,
                            'timestamp' => $r['timestamp'], 'user' => $r['user'], 'comment' => $r['comment']];
                    }
                }
                return $this->slice($items, $q, 'rc');
            case 'allrevisions':
                $items = [];
                foreach ($this->revisions as $id => $r) {
                    if ($r['timestamp'] >= $q['arvstart'] && $r['timestamp'] <= $q['arvend'] && isset($this->pages[$r['title']])) {
                        $items[] = $this->pageRef($r['title']) + ['revisions' => [['revid' => $id, 'timestamp' => $r['timestamp'],
                            'user' => $r['user'], 'comment' => $r['comment'], 'size' => $r['size']]]];
                    }
                }
                return $this->slice($items, $q, 'arv');
            case 'logevents':
                $items = [];
                foreach ($this->pages as $t => $p) {
                    $c = $p['created'];
                    if ($c >= $q['lestart'] && $c <= $q['leend']) {
                        $items[] = ['ns' => $p['ns'], 'title' => $t, 'pageid' => $p['pageid'], 'timestamp' => $c, 'user' => 'Alice', 'comment' => 'create'];
                    }
                }
                return $this->slice($items, $q, 'le');
            case 'allimages':
                $items = [];
                foreach ($this->files as $name => $f) {
                    if ((!isset($q['aiprefix']) || str_starts_with($name, $q['aiprefix'])) && (!isset($q['aimime']) || $q['aimime'] === $f['mime'])) {
                        $items[] = ['name' => $name, 'title' => 'File:' . $name, 'ns' => 6] + array_diff_key($f, ['bytes' => 1, 'sha1' => 1]);
                    }
                }
                return $this->slice($items, $q, 'ai');
        }
        throw new ApiError('unknown_list');
    }

    private function generator(array $q): array
    {
        switch ($q['generator']) {
            case 'search':
                [$items] = $this->listModule(['list' => 'search', 'srsearch' => $q['gsrsearch'], 'srlimit' => $q['gsrlimit'] ?? 10,
                    'srnamespace' => $q['gsrnamespace'] ?? 0]);
                return [array_map(static fn ($i) => $i['title'], $items), []];
            case 'links':
                $title = $this->byId((int)$q['pageids']);
                return $this->slice($this->linksOf($title), $q, 'gpl');
            case 'allpages':
                [$items, $cont] = $this->listModule(['list' => 'allpages', 'apnamespace' => $q['gapnamespace'] ?? 0,
                    'aplimit' => $q['gaplimit'] ?? 10, 'apcontinue' => $q['gapcontinue'] ?? null]);
                if ($cont) {
                    $cont = ['continue' => 'gapcontinue||', 'gapcontinue' => $cont['apcontinue']];
                }
                return [array_map(static fn ($i) => $i['title'], $items), $cont];
        }
        throw new ApiError('unknown_generator');
    }

    private function byId(int $id): string
    {
        foreach ($this->pages as $t => $p) {
            if ($p['pageid'] === $id) {
                return $t;
            }
        }
        throw new ApiError('nosuchpageid');
    }

    private function pagesModule(array $q): array
    {
        $extra = [];
        $requested = [];
        if (isset($q['revids'])) {
            $rev = (int)$q['revids'];
            if (!isset($this->revisions[$rev])) {
                return [[], ['badrevids' => [(string)$rev => ['revid' => $rev, 'missing' => true]]], []];
            }
            $requested[] = $this->revisions[$rev]['title'];
        } elseif (isset($q['pageids'])) {
            $requested[] = $this->byId((int)$q['pageids']);
        } else {
            foreach (explode('|', (string)$q['titles']) as $t) {
                $n = self::normalise($t);
                if ($n !== $t) {
                    $extra['normalized'][] = ['from' => $t, 'to' => $n];
                }
                $requested[] = $n;
            }
        }
        $props = explode('|', (string)($q['prop'] ?? ''));
        $pages = [];
        $cont = [];
        foreach ($requested as $title) {
            if ($title === 'Privata') {
                throw new ApiError('readapidenied');
            }
            if (preg_match('/[|#<>\[\]{}]/', $title) || $title === '') {
                $pages[] = ['title' => $title, 'invalidreason' => 'bad', 'invalid' => true];
                continue;
            }
            if (!isset($this->pages[$title])) {
                $p = ['ns' => self::ns($title), 'title' => $title, 'missing' => true];
                if (in_array('info', $props, true)) {
                    $p += ['contentmodel' => 'wikitext', 'protection' => []];
                }
                if (in_array('imageinfo', $props, true) && self::ns($title) === 6 && isset($this->files[substr($title, 5)])) {
                    $p['imageinfo'] = [array_diff_key($this->files[substr($title, 5)], ['bytes' => 1])];
                }
                $pages[] = $p;
                continue;
            }
            $page = $this->pages[$title];
            $p = ['pageid' => $page['pageid'], 'ns' => $page['ns'], 'title' => $title];
            $last = end($page['revs']);
            foreach ($props as $prop) {
                switch ($prop) {
                    case 'info':
                        $p += ['contentmodel' => $page['contentmodel'], 'pagelanguage' => 'it', 'touched' => $this->revisions[$last]['timestamp'],
                            'lastrevid' => $last, 'length' => strlen($this->text($title)), 'protection' => $page['protection'],
                            'fullurl' => 'https://wiki.example.org/wiki/' . rawurlencode(str_replace(' ', '_', $title))];
                        if ($this->isRedirect($title) !== null) {
                            $p['redirect'] = true;
                        }
                        if (isset($q['inprop']) && str_contains($q['inprop'], 'displaytitle')) {
                            $p['displaytitle'] = '<span>' . htmlspecialchars($title) . '</span>';
                        }
                        break;
                    case 'revisions':
                        $ids = isset($q['revids']) ? [(int)$q['revids']] : [$last];
                        if (!isset($q['revids']) && ($q['rvlimit'] ?? 1) > 1) {
                            $ids = array_slice(array_reverse($page['revs']), 0, (int)$q['rvlimit']);
                        }
                        $p['revisions'] = [];
                        foreach ($ids as $id) {
                            $r = $this->revisions[$id];
                            $rv = ['revid' => $id, 'parentid' => $this->parent($title, $id), 'timestamp' => $r['timestamp'], 'user' => $r['user'],
                                'comment' => $r['comment'], 'size' => $r['size'], 'sha1' => sha1($r['text'])];
                            if (str_contains((string)($q['rvprop'] ?? ''), 'content')) {
                                $content = $r['text'];
                                if (isset($q['rvsection'])) {
                                    $content = $this->sectionText($content, (int)$q['rvsection']);
                                }
                                $rv['slots'] = ['main' => ['contentmodel' => 'wikitext', 'content' => $content]];
                            }
                            $p['revisions'][] = $rv;
                        }
                        break;
                    case 'categories':
                        $p['categories'] = array_map(static fn ($c) => ['ns' => 14, 'title' => $c], $this->categoriesOf($title));
                        break;
                    case 'links':
                        $links = array_map(static fn ($l) => ['ns' => self::ns($l), 'title' => $l], $this->linksOf($title));
                        if (isset($q['plnamespace'])) {
                            $links = array_values(array_filter($links, static fn ($l) => $l['ns'] === (int)$q['plnamespace']));
                        }
                        [$p['links'], $cont] = $this->slice($links, $q, 'pl');
                        break;
                    case 'extlinks':
                        preg_match_all('/\[(https?:\/\/[^\s\]]+)/', $this->text($title), $m);
                        $p['extlinks'] = array_map(static fn ($u) => ['url' => $u], $m[1]);
                        break;
                    case 'redirects':
                        $p['redirects'] = [];
                        foreach (array_keys($this->pages) as $t) {
                            if ($this->isRedirect($t) === $title) {
                                $p['redirects'][] = $this->pageRef($t);
                            }
                        }
                        break;
                    case 'templates':
                        preg_match_all('/\{\{([^}|]+)/', $this->text($title), $m);
                        $p['templates'] = array_map(static fn ($t) => ['ns' => 10, 'title' => 'Template:' . trim($t)], $m[1]);
                        break;
                    case 'contributors':
                        $users = [];
                        foreach ($page['revs'] as $id) {
                            $users[$this->revisions[$id]['user']] = true;
                        }
                        $p['contributors'] = array_map(static fn ($u) => ['userid' => crc32($u) % 1000, 'name' => $u], array_keys($users));
                        $p['anoncontributors'] = 1;
                        break;
                    case 'categoryinfo':
                        $n = 0;
                        foreach (array_keys($this->pages) as $t) {
                            if (in_array($title, $this->categoriesOf($t), true)) {
                                $n++;
                            }
                        }
                        $p['categoryinfo'] = ['size' => $n, 'pages' => $n, 'files' => 0, 'subcats' => 0];
                        break;
                    case 'imageinfo':
                        $f = $this->files[substr($title, 5)] ?? null;
                        if ($f !== null) {
                            $p['imageinfo'] = [array_diff_key($f, ['bytes' => 1]) + ['comment' => 'upload']];
                        }
                        break;
                    case 'fileusage':
                        $name = substr($title, 5);
                        $p['fileusage'] = [];
                        foreach (array_keys($this->pages) as $t) {
                            if (str_contains($this->text($t), $name)) {
                                $p['fileusage'][] = $this->pageRef($t);
                            }
                        }
                        break;
                    case 'pageprops':
                        $p['pageprops'] = ['defaultsort' => 'X'];
                        break;
                }
            }
            $pages[] = $p;
        }
        return [$pages, $extra, $cont];
    }

    private function parent(string $title, int $rev): int
    {
        $revs = $this->pages[$title]['revs'];
        $i = array_search($rev, $revs, true);
        return $i > 0 ? $revs[$i - 1] : 0;
    }

    /** @return list<array{0: int, 1: string, 2: int, 3: int}> section index, heading, offset, level */
    private static function sections(string $text): array
    {
        preg_match_all('/^(={2,6})\s*(.+?)\s*\1\s*$/m', $text, $m, PREG_OFFSET_CAPTURE);
        $out = [];
        foreach ($m[0] as $i => $match) {
            $out[] = [$i + 1, $m[2][$i][0], $match[1], strlen($m[1][$i][0])];
        }
        return $out;
    }

    private function sectionText(string $text, int $section): string
    {
        $s = self::sections($text);
        if ($section === 0) {
            return substr($text, 0, $s[0][2] ?? strlen($text));
        }
        if (!isset($s[$section - 1])) {
            throw new ApiError('nosuchsection');
        }
        $start = $s[$section - 1][2];
        $end = $s[$section][2] ?? strlen($text);
        return rtrim(substr($text, $start, $end - $start), "\n");
    }

    private function replaceSection(string $text, int $section, string $new): string
    {
        $s = self::sections($text);
        if ($section === 0) {
            return $new . "\n" . substr($text, $s[0][2] ?? strlen($text));
        }
        if (!isset($s[$section - 1])) {
            throw new ApiError('nosuchsection');
        }
        $start = $s[$section - 1][2];
        $end = $s[$section][2] ?? strlen($text);
        return substr($text, 0, $start) . $new . "\n" . substr($text, $end);
    }

    // ---- Other actions ------------------------------------------------

    private function compare(array $q): array
    {
        if (isset($q['fromrev'])) {
            $from = $this->revisions[(int)$q['fromrev']] ?? throw new ApiError('nosuchrevid');
            $fromText = $from['text'];
            $fromTitle = $from['title'];
        } else {
            $fromText = (string)($q['fromtext-main'] ?? '');
            $fromTitle = null;
        }
        if (isset($q['torev']) && !isset($q['totext-main'])) {
            $to = $this->revisions[(int)$q['torev']] ?? throw new ApiError('nosuchrevid');
            $toText = $to['text'];
            $toTitle = $to['title'];
        } elseif (isset($q['tosection-main'])) {
            $base = $this->revisions[(int)$q['torev']];
            $toText = $this->replaceSection($base['text'], (int)$q['tosection-main'], (string)$q['totext-main']);
            $toTitle = $base['title'];
        } else {
            $toText = (string)($q['totext-main'] ?? '');
            $toTitle = $fromTitle;
        }
        $old = explode("\n", $fromText);
        $new = explode("\n", $toText);
        $body = '';
        foreach (array_diff($old, $new) as $l) {
            $body .= '<tr><td class="diff-marker"></td><td class="diff-deletedline"><div>' . htmlspecialchars($l) . '</div></td></tr>';
        }
        foreach (array_diff($new, $old) as $l) {
            $body .= '<tr><td class="diff-marker"></td><td class="diff-addedline"><div>' . htmlspecialchars($l) . '</div></td></tr>';
        }
        $r = ['body' => $body];
        if (isset($q['fromrev'])) {
            $r += ['fromid' => $this->pages[$fromTitle]['pageid'], 'fromrevid' => (int)$q['fromrev'], 'fromtitle' => $fromTitle];
        }
        if (isset($q['torev'])) {
            $r += ['toid' => $this->pages[$toTitle]['pageid'], 'torevid' => (int)$q['torev'], 'totitle' => $toTitle];
        }
        return ['compare' => $r];
    }

    private function parse(array $q): array
    {
        $title = $this->byId((int)$q['pageid']);
        $sections = array_map(
            static fn ($s) => ['toclevel' => 1, 'level' => (string)$s[3], 'line' => '<b>' . $s[1] . '</b>',
            'number' => (string)$s[0], 'index' => (string)$s[0], 'fromtitle' => $title, 'byteoffset' => $s[2], 'anchor' => str_replace(' ', '_', $s[1])],
            self::sections($this->text($title))
        );
        return ['parse' => ['title' => $title, 'pageid' => (int)$q['pageid'], 'revid' => $this->lastRev($title), 'sections' => $sections]];
    }

    private function templateData(array $q): array
    {
        if (!in_array('TemplateData', $this->extensions, true)) {
            throw new ApiError('unknown_action');
        }
        $t = self::normalise((string)$q['titles']);
        return ['pages' => [(string)$this->pages[$t]['pageid'] => ['title' => $t, 'description' => ['it' => 'Infobox'],
            'params' => ['name' => ['label' => 'Name', 'required' => true]], 'paramOrder' => ['name'], 'format' => 'inline']]];
    }

    private function needRight(string $right): void
    {
        if (!in_array($right, $this->rights, true)) {
            throw new ApiError('permissiondenied');
        }
    }

    private function edit(array $q): array
    {
        $this->needRight('edit');
        if (isset($q['md5']) && $q['md5'] !== md5((string)($q['text'] ?? ''))) {
            throw new ApiError('badmd5');
        }
        if (isset($q['createonly'])) {
            $this->needRight('createpage');
            $title = self::normalise((string)$q['title']);
            if (isset($this->pages[$title])) {
                throw new ApiError('articleexists');
            }
            $p = $this->createPage($title, (string)$q['text'], self::ACCOUNT, (string)$q['summary']);
            return ['edit' => ['result' => 'Success', 'pageid' => $p['pageid'], 'title' => $title, 'new' => true, 'newrevid' => end($p['revs'])]];
        }
        $title = isset($q['pageid']) ? $this->byId((int)$q['pageid']) : self::normalise((string)$q['title']);
        if (!isset($this->pages[$title])) {
            throw new ApiError('missingtitle');
        }
        if ($this->pages[$title]['protection'] !== []) {
            throw new ApiError('protectedpage');
        }
        $last = $this->lastRev($title);
        if (isset($q['baserevid']) && (int)$q['baserevid'] !== $last) {
            throw new ApiError('editconflict');
        }
        $old = $this->text($title);
        if (isset($q['undo'])) {
            $new = $this->revisions[(int)$q['undoafter']]['text'];
        } elseif (isset($q['appendtext'])) {
            $new = $old . $q['appendtext'];
        } elseif (isset($q['section'])) {
            $new = $this->replaceSection($old, (int)$q['section'], (string)$q['text']);
        } else {
            $new = (string)$q['text'];
        }
        if ($new === $old) {
            return ['edit' => ['result' => 'Success', 'pageid' => $this->pages[$title]['pageid'], 'title' => $title, 'nochange' => true]];
        }
        $rev = $this->editPage($title, static fn () => $new, self::ACCOUNT, (string)($q['summary'] ?? ''));
        $this->log[] = ['action' => 'edit', 'title' => $title, 'params' => $q];
        return ['edit' => ['result' => 'Success', 'pageid' => $this->pages[$title]['pageid'], 'title' => $title,
            'oldrevid' => $last, 'newrevid' => $rev]];
    }

    private function move(array $q): array
    {
        $this->needRight('move');
        $from = $this->byId((int)$q['fromid']);
        $to = self::normalise((string)$q['to']);
        if (isset($this->pages[$to])) {
            throw new ApiError('articleexists');
        }
        $this->pages[$to] = $this->pages[$from];
        $this->pages[$to]['title'] = $to;
        unset($this->pages[$from]);
        $this->createPage($from, '#REDIRECT [[' . $to . ']]', self::ACCOUNT, 'move');
        $this->log[] = ['action' => 'move', 'from' => $from, 'to' => $to];
        return ['move' => ['from' => $from, 'to' => $to, 'reason' => $q['reason'] ?? '']];
    }

    private function delete(array $q): array
    {
        $this->needRight('delete');
        $title = $this->byId((int)$q['pageid']);
        unset($this->pages[$title]);
        $this->log[] = ['action' => 'delete', 'title' => $title];
        return ['delete' => ['title' => $title, 'reason' => $q['reason'] ?? '', 'logid' => 77]];
    }

    private function upload(array $q): array
    {
        $this->needRight('upload');
        $file = $q['file'] ?? null;
        if (!$file instanceof \CURLStringFile) {
            throw new ApiError('nofile');
        }
        if (isset($q['ignorewarnings'])) {
            throw new ApiError('unexpected-ignorewarnings');
        }
        $name = self::normalise((string)$q['filename']);
        if (isset($this->files[$name])) {
            return ['upload' => ['result' => 'Warning', 'warnings' => ['exists' => $name]]];
        }
        $this->files[$name] = ['size' => strlen($file->data), 'mime' => $file->mime, 'sha1' => sha1($file->data), 'bytes' => $file->data,
            'url' => $this->imagesBase . $name, 'timestamp' => '2026-12-01T00:00:00Z', 'user' => self::ACCOUNT, 'mediatype' => 'BITMAP'];
        $this->log[] = ['action' => 'upload', 'filename' => $name];
        return ['upload' => ['result' => 'Success', 'filename' => $name]];
    }
}
