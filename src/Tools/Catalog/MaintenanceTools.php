<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tools\Catalog;

use MediaWikiMcp\Auth\Permissions;
use MediaWikiMcp\Tools\Schema;
use MediaWikiMcp\Tools\ToolContext;
use MediaWikiMcp\Tools\ToolError;
use MediaWikiMcp\Tools\ToolRegistry;

/** Wiki-wide statistics and MediaWiki maintenance reports (Special pages). */
final class MaintenanceTools extends ToolGroup
{
    private const CAT = 'maintenance';

    /** Tool name => [Special page report, title, description]. */
    private const REPORTS = [
        'get-short-pages' => ['Shortpages', 'Short pages', 'List the shortest content pages (value = size in bytes).'],
        'get-long-pages' => ['Longpages', 'Long pages', 'List the longest content pages (value = size in bytes).'],
        'get-double-redirects' => ['DoubleRedirects', 'Double redirects', 'List redirects that point to other redirects.'],
        'get-broken-redirects' => ['BrokenRedirects', 'Broken redirects', 'List redirects that point to missing pages.'],
        'get-dead-end-pages' => ['Deadendpages', 'Dead-end pages', 'List pages without links to other pages.'],
        'get-unused-categories' => ['Unusedcategories', 'Unused categories', 'List category pages with no members and no use (MediaWiki report).'],
    ];

    /** Reports sampled by get-wiki-health. */
    private const HEALTH = [
        'orphanPages' => 'Lonelypages', 'wantedPages' => 'Wantedpages', 'deadEndPages' => 'Deadendpages',
        'doubleRedirects' => 'DoubleRedirects', 'brokenRedirects' => 'BrokenRedirects', 'uncategorizedPages' => 'Uncategorizedpages',
        'unusedCategories' => 'Unusedcategories', 'unusedFiles' => 'Unusedimages', 'wantedCategories' => 'Wantedcategories',
    ];

    public function __construct(private readonly int $max)
    {
    }

    public function register(ToolRegistry $r): void
    {
        $report = Schema::listOut(['report' => ['type' => 'string'], 'cached' => ['type' => 'boolean'],
            'cachedAt' => ['type' => ['string', 'null']]]);

        $this->tool(
            $r,
            self::CAT,
            'get-orphan-pages',
            'Orphan pages',
            'List orphaned pages from the MediaWiki Lonelypages report.' . self::MORE,
            $this->paging($this->max),
            [],
            static fn (array $a, ToolContext $c) => $c->report('Lonelypages', $a),
            Permissions::READ,
            ['legacy' => true, 'output' => $report]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-broken-links',
            'Broken links',
            'Without title show Wantedpages. With title check internal links on that page. Follow nextCursor even when items is empty.' . self::MORE,
            ['title' => Schema::title()] + $this->paging($this->max),
            [],
            $this->brokenLinks(...),
            Permissions::READ,
            ['legacy' => true, 'output' => Schema::listOut()]
        );

        foreach (self::REPORTS as $name => [$page, $title, $description]) {
            $this->tool(
                $r,
                self::CAT,
                $name,
                $title,
                $description . ' Reports may be cached by MediaWiki.' . self::MORE,
                $this->paging($this->max),
                [],
                static fn (array $a, ToolContext $c) => $c->report($page, $a),
                Permissions::READ,
                ['output' => $report]
            );
        }

        $this->tool(
            $r,
            self::CAT,
            'get-wiki-statistics',
            'Wiki statistics',
            'Return site statistics (pages, articles, edits, files, users, active users) and the MediaWiki version.',
            [],
            [],
            $this->statistics(...),
            Permissions::READ,
            ['output' => Schema::out(['statistics' => ['type' => 'object'],
            'mediawikiVersion' => ['type' => 'string']])]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-wiki-health',
            'Wiki health',
            'Summarise maintenance indicators: statistics plus sampled counts from orphan, wanted, dead-end, redirect, category and file reports. Counts are capped at sampleSize.',
            ['sampleSize' => Schema::int(10, 50, 'Items sampled per report (default 50).')],
            [],
            $this->health(...),
            Permissions::READ,
            ['output' => Schema::out(['statistics' => ['type' => 'object'], 'indicators' => ['type' => 'object'],
            'unavailable' => ['type' => 'array']])]
        );
    }

    private function brokenLinks(array $a, ToolContext $c): array
    {
        if (($a['title'] ?? '') === '') {
            return $c->report('Wantedpages', $a);
        }
        $p = $c->existingPage($a['title']);
        $extra = ['source' => $p['title'], 'revision' => $p['lastrevid']];
        return $c->paginate(
            ['generator' => 'links', 'pageids' => $p['pageid'], 'gpllimit' => $c->limit($a), 'prop' => 'info'],
            (string)($a['cursor'] ?? ''),
            static function (array $d) use ($extra): array {
                $pages = (array)($d['query']['pages'] ?? []);
                $items = array_values(array_map(
                    static fn ($x) => ['title' => $x['title'], 'ns' => $x['ns']],
                    array_filter($pages, static fn ($x) => isset($x['missing']) && !isset($x['invalid']))
                ));
                return [$items, $extra + ['examined' => count($pages)]];
            },
            $extra
        );
    }

    private function statistics(array $a, ToolContext $c): array
    {
        $q = $c->query(['meta' => 'siteinfo', 'siprop' => 'statistics|general']);
        $g = $q['general'] ?? [];
        return ['siteName' => $g['sitename'] ?? null, 'mediawikiVersion' => (string)($g['generator'] ?? ''),
            'mainPage' => $g['mainpage'] ?? null, 'language' => $g['lang'] ?? null,
            'statistics' => (object)array_intersect_key(
                (array)($q['statistics'] ?? []),
                array_flip(['pages', 'articles', 'edits', 'images', 'users', 'activeusers', 'admins', 'jobs'])
            )];
    }

    private function health(array $a, ToolContext $c): array
    {
        $sample = (int)($a['sampleSize'] ?? 50);
        $stats = (array)($this->statistics([], $c)['statistics']);
        $indicators = [];
        $unavailable = [];
        foreach (self::HEALTH as $key => $page) {
            try {
                $d = $c->api->read(['action' => 'query', 'list' => 'querypage', 'qppage' => $page, 'qplimit' => $sample]);
                $qp = $d['query']['querypage'] ?? [];
                if (!isset($qp['name']) || !empty($qp['disabled'])) {
                    $unavailable[] = $page;
                    continue;
                }
                $count = count((array)($qp['results'] ?? []));
                $capped = isset($d['continue']);
                $indicators[$key] = ['report' => $page, 'count' => $count, 'atLeast' => $capped, 'cached' => $qp['cached'] ?? false,
                    'cachedAt' => $qp['cachedtimestamp'] ?? null];
            } catch (ToolError) {
                $unavailable[] = $page;
            }
        }
        $articles = (int)($stats['articles'] ?? 0);
        $notes = [];
        if ($articles > 0 && isset($indicators['orphanPages']) && !$indicators['orphanPages']['atLeast']) {
            $notes[] = sprintf('%.1f%% of content pages are orphaned.', 100 * $indicators['orphanPages']['count'] / $articles);
        }
        foreach ($indicators as $key => $i) {
            if ($i['count'] > 0) {
                $notes[] = $key . ': ' . ($i['atLeast'] ? 'at least ' : '') . $i['count'] . '. Use the matching get-* tool for the list.';
            }
        }
        return ['statistics' => (object)$stats, 'indicators' => (object)$indicators, 'unavailable' => $unavailable,
            'notes' => $notes, 'sampleSize' => $sample];
    }
}
