<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tools\Catalog;

use MediaWikiMcp\Tools\Schema;
use MediaWikiMcp\Tools\ToolContext;
use MediaWikiMcp\Tools\ToolError;
use MediaWikiMcp\Tools\ToolRegistry;

/** Full-text, title and metadata searches. */
final class SearchTools extends ToolGroup
{
    private const CAT = 'search';
    private const SORTS = ['relevance', 'last_edit_desc', 'last_edit_asc', 'create_timestamp_desc', 'create_timestamp_asc',
        'title_natural_asc', 'title_natural_desc', 'incoming_links_desc', 'incoming_links_asc', 'just_match', 'random', 'none'];

    public function __construct(private readonly int $max)
    {
    }

    public function register(ToolRegistry $r): void
    {
        $query = Schema::string(300, 'Search text.');
        $namespaces = Schema::arrayOf(Schema::namespace(), 1, 20);
        $out = Schema::listOut(['totalHits' => ['type' => ['integer', 'null']], 'backend' => ['type' => 'string']]);

        $this->tool(
            $r,
            self::CAT,
            'search',
            'Search pages',
            'Search up to ten main namespace pages.',
            ['query' => Schema::string(300)],
            ['query'],
            $this->legacySearch(...),
            'read',
            ['legacy' => true,
            'output' => Schema::out(['results' => ['type' => 'array']])]
        );

        $this->tool(
            $r,
            self::CAT,
            'advanced-search',
            'Advanced search',
            'Search with namespaces, title or text mode, sort order and CirrusSearch filters (intitle, incategory). Unsupported options are reported, not silently ignored.' . self::MORE,
            ['query' => $query, 'namespaces' => $namespaces, 'what' => Schema::enum(['text', 'title', 'nearmatch']),
                'sort' => Schema::enum(self::SORTS), 'intitle' => Schema::string(200), 'incategory' => Schema::title()] + $this->paging($this->max),
            ['query'],
            $this->advanced(...),
            'read',
            ['output' => $out]
        );

        $this->tool(
            $r,
            self::CAT,
            'search-by-namespace',
            'Search in namespace',
            'Full-text search restricted to one namespace.' . self::MORE,
            ['query' => $query, 'namespace' => Schema::namespace()] + $this->paging($this->max),
            ['query', 'namespace'],
            fn (array $a, ToolContext $c) => $this->run($a, $c, $a['query'], [(int)$a['namespace']], 'text'),
            'read',
            ['output' => $out]
        );

        $this->tool(
            $r,
            self::CAT,
            'search-in-content',
            'Search in content',
            'Search page text only. exactPhrase searches for the literal phrase.' . self::MORE,
            ['query' => $query, 'namespaces' => $namespaces, 'exactPhrase' => Schema::bool()] + $this->paging($this->max),
            ['query'],
            function (array $a, ToolContext $c): array {
                $q = ($a['exactPhrase'] ?? false) ? '"' . str_replace('"', ' ', $a['query']) . '"' : $a['query'];
                return $this->run($a, $c, $q, $a['namespaces'] ?? [0], 'text');
            },
            'read',
            ['output' => $out]
        );

        $this->tool(
            $r,
            self::CAT,
            'search-by-category',
            'Search in category',
            'Find pages in a category, optionally matching text. Uses CirrusSearch incategory when available, otherwise filters category members by title.' . self::MORE,
            ['category' => Schema::title(), 'query' => $query] + $this->paging($this->max),
            ['category'],
            $this->byCategory(...),
            'read',
            ['output' => $out]
        );

        $this->tool(
            $r,
            self::CAT,
            'search-by-author',
            'Pages by author',
            'List pages edited (or created, with createdOnly) by a user, optionally filtered by title text.' . self::MORE,
            ['user' => Schema::title(85, 'User name without the User: prefix.'), 'query' => $query, 'namespace' => Schema::namespace(),
            'createdOnly' => Schema::bool()] + $this->paging($this->max),
            ['user'],
            $this->byAuthor(...),
            'read',
            ['output' => Schema::listOut()]
        );

        $this->tool(
            $r,
            self::CAT,
            'search-by-date',
            'Pages by date',
            'List revisions (mode modified) or page creations (mode created) between two ISO 8601 dates, oldest first.' . self::MORE,
            ['from' => Schema::timestamp('Start, e.g. 2026-01-31 or 2026-01-31T12:00:00Z.'), 'to' => Schema::timestamp('End (default now).'),
                'mode' => Schema::enum(['modified', 'created']), 'namespace' => Schema::namespace()] + $this->paging($this->max),
            ['from'],
            $this->byDate(...),
            'read',
            ['output' => Schema::listOut()]
        );
    }

    private function legacySearch(array $a, ToolContext $c): array
    {
        $q = $c->query(['generator' => 'search', 'gsrsearch' => $a['query'], 'gsrnamespace' => 0, 'gsrlimit' => 10,
            'prop' => 'info', 'inprop' => 'url']);
        $items = (array)($q['pages'] ?? []);
        usort($items, static fn ($x, $y) => ($x['index'] ?? 0) <=> ($y['index'] ?? 0));
        $results = [];
        foreach ($c->filterReadable($items) as $item) {
            $results[] = ['id' => $item['title'], 'title' => $item['title'], 'url' => $item['fullurl'] ?? $c->config->api()];
        }
        return ['results' => $results];
    }

    private function advanced(array $a, ToolContext $c): array
    {
        $cirrus = $c->api->hasExtension('CirrusSearch');
        $query = $a['query'];
        foreach (['intitle' => 'intitle', 'incategory' => 'incategory'] as $arg => $keyword) {
            if (!isset($a[$arg])) {
                continue;
            }
            if (!$cirrus) {
                throw new ToolError("The $arg filter needs the CirrusSearch extension, which this wiki does not have.");
            }
            $value = $arg === 'incategory' ? $c->stripNamespace($a[$arg], 14) : $a[$arg];
            $query .= ' ' . $keyword . ':"' . str_replace('"', ' ', $value) . '"';
        }
        $extra = [];
        if (isset($a['sort']) && $a['sort'] !== 'relevance') {
            if (!$cirrus) {
                throw new ToolError('Sorting needs the CirrusSearch extension, which this wiki does not have.');
            }
            $extra['srsort'] = $a['sort'];
        }
        return $this->run($a, $c, $query, $a['namespaces'] ?? [0], $a['what'] ?? 'text', $extra);
    }

    private function byCategory(array $a, ToolContext $c): array
    {
        $cat = $c->stripNamespace($a['category'], 14);
        if ($c->api->hasExtension('CirrusSearch')) {
            $q = 'incategory:"' . str_replace('"', ' ', $cat) . '"' . (isset($a['query']) ? ' ' . $a['query'] : '');
            return $this->run($a, $c, $q, [0], 'text');
        }
        $needle = isset($a['query']) ? mb_strtolower($a['query']) : null;
        return $c->paginate(['list' => 'categorymembers', 'cmtitle' => 'Category:' . $cat, 'cmprop' => 'ids|title|type|timestamp',
            'cmlimit' => $c->limit($a)], (string)($a['cursor'] ?? ''), static function (array $d) use ($needle, $c): array {
                $items = (array)($d['query']['categorymembers'] ?? []);
                if ($needle !== null) {
                    $items = array_filter($items, static fn ($i) => str_contains(mb_strtolower((string)($i['title'] ?? '')), $needle));
                }
                return [$c->filterReadable(array_values($items)), ['backend' => 'categorymembers',
                    'notice' => 'Without CirrusSearch the query only filters member titles. Follow nextCursor even when items is empty.']];
            }, ['category' => $cat]);
    }

    private function byAuthor(array $a, ToolContext $c): array
    {
        $params = ['list' => 'usercontribs', 'ucuser' => $a['user'], 'uclimit' => $c->limit($a),
            'ucprop' => 'ids|title|timestamp|comment|size|flags'];
        if (isset($a['namespace'])) {
            $c->checkReadNamespace((int)$a['namespace']);
            $params['ucnamespace'] = $a['namespace'];
        }
        if ($a['createdOnly'] ?? false) {
            $params['ucshow'] = 'new';
        }
        $needle = isset($a['query']) ? mb_strtolower($a['query']) : null;
        return $c->paginate($params, (string)($a['cursor'] ?? ''), static function (array $d) use ($needle, $c): array {
            $items = (array)($d['query']['usercontribs'] ?? []);
            if ($needle !== null) {
                $items = array_filter($items, static fn ($i) => str_contains(mb_strtolower((string)($i['title'] ?? '')), $needle));
            }
            $items = array_map(static fn ($i) => array_intersect_key($i, array_flip(['pageid', 'revid', 'ns', 'title', 'timestamp',
                'comment', 'size', 'new', 'minor', 'top'])), $items);
            return [$c->filterReadable(array_values($items)), []];
        });
    }

    private function byDate(array $a, ToolContext $c): array
    {
        $from = self::isoTime($a['from']);
        $to = isset($a['to']) ? self::isoTime($a['to'], true) : gmdate('Y-m-d\TH:i:s\Z', $c->now());
        if (strtotime($from) > strtotime($to)) {
            throw new ToolError('from must not be after to.');
        }
        $ns = isset($a['namespace']) ? (int)$a['namespace'] : null;
        if ($ns !== null) {
            $c->checkReadNamespace($ns);
        }
        if (($a['mode'] ?? 'modified') === 'created') {
            $params = ['list' => 'logevents', 'letype' => 'create', 'lestart' => $from, 'leend' => $to, 'ledir' => 'newer',
                'leprop' => 'title|ids|timestamp|user|comment', 'lelimit' => $c->limit($a)];
            if ($ns !== null) {
                $params['lenamespace'] = $ns;
            }
            return $c->paginate($params, (string)($a['cursor'] ?? ''), static fn (array $d) => [$c->filterReadable(array_map(
                static fn ($e) => array_intersect_key($e, array_flip(['ns', 'title', 'pageid', 'revid', 'timestamp', 'user', 'comment'])),
                (array)($d['query']['logevents'] ?? [])
            )), ['mode' => 'created']]);
        }
        $params = ['list' => 'allrevisions', 'arvstart' => $from, 'arvend' => $to, 'arvdir' => 'newer',
            'arvprop' => 'ids|timestamp|user|comment|size', 'arvlimit' => $c->limit($a)];
        if ($ns !== null) {
            $params['arvnamespace'] = $ns;
        }
        return $c->paginate($params, (string)($a['cursor'] ?? ''), static function (array $d) use ($c): array {
            $items = [];
            foreach ((array)($d['query']['allrevisions'] ?? []) as $page) {
                foreach ((array)($page['revisions'] ?? []) as $rev) {
                    $items[] = ['title' => $page['title'] ?? '', 'ns' => $page['ns'] ?? 0, 'pageid' => $page['pageid'] ?? null]
                        + array_intersect_key($rev, array_flip(['revid', 'timestamp', 'user', 'comment', 'size']));
                }
            }
            return [$c->filterReadable($items), ['mode' => 'modified']];
        });
    }

    private static function isoTime(string $value, bool $endOfDay = false): string
    {
        if (strlen($value) === 10) {
            $value .= $endOfDay ? 'T23:59:59Z' : 'T00:00:00Z';
        } elseif (!preg_match('/(Z|[+-][0-9]{2}:[0-9]{2})$/', $value)) {
            $value .= strlen($value) === 16 ? ':00Z' : 'Z';
        }
        $t = strtotime($value);
        if ($t === false) {
            throw new ToolError('Invalid date.');
        }
        return gmdate('Y-m-d\TH:i:s\Z', $t);
    }

    /**
     * @param list<int> $namespaces
     * @param array<string, mixed> $extra
     */
    private function run(array $a, ToolContext $c, string $query, array $namespaces, string $what, array $extra = []): array
    {
        foreach ($namespaces as $ns) {
            $c->checkReadNamespace((int)$ns);
        }
        $params = ['list' => 'search', 'srsearch' => $query, 'srnamespace' => implode('|', $namespaces), 'srwhat' => $what,
            'srlimit' => $c->limit($a), 'srprop' => 'size|wordcount|timestamp|snippet', 'srinfo' => 'totalhits|suggestion'] + $extra;
        $cirrus = $c->api->hasExtension('CirrusSearch');
        return $c->paginate($params, (string)($a['cursor'] ?? ''), static function (array $d) use ($c, $cirrus): array {
            $items = array_map(static fn ($s) => [
                'title' => $s['title'] ?? '', 'ns' => $s['ns'] ?? 0, 'pageid' => $s['pageid'] ?? null,
                'size' => $s['size'] ?? null, 'wordcount' => $s['wordcount'] ?? null, 'timestamp' => $s['timestamp'] ?? null,
                'snippet' => html_entity_decode(strip_tags((string)($s['snippet'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            ], (array)($d['query']['search'] ?? []));
            $info = $d['query']['searchinfo'] ?? [];
            return [$c->filterReadable($items), ['totalHits' => $info['totalhits'] ?? null, 'suggestion' => $info['suggestion'] ?? null,
                'backend' => $cirrus ? 'CirrusSearch' : 'default']];
        });
    }
}
