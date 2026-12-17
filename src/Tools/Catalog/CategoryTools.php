<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tools\Catalog;

use MediaWikiMcp\Auth\Permissions;
use MediaWikiMcp\Tools\Schema;
use MediaWikiMcp\Tools\ToolContext;
use MediaWikiMcp\Tools\ToolError;
use MediaWikiMcp\Tools\ToolRegistry;

/** Category browsing and single-page categorisation. */
final class CategoryTools extends ToolGroup
{
    private const CAT = 'categories';

    public function __construct(private readonly int $max)
    {
    }

    public function register(ToolRegistry $r): void
    {
        $title = Schema::title();
        $write = Schema::out(['result' => ['type' => 'string'], 'unchanged' => ['type' => 'boolean'], 'newrevid' => ['type' => 'integer']]);

        $this->tool(
            $r,
            self::CAT,
            'get-categories',
            'Page categories',
            'List up to 50 categories of one page. Works for category pages too (parent categories).',
            ['title' => $title],
            ['title'],
            $this->pageCategories(...),
            Permissions::READ,
            ['legacy' => true,
            'output' => Schema::out(['title' => ['type' => 'string'],
            'categories' => ['type' => 'array']])]
        );

        $this->tool(
            $r,
            self::CAT,
            'list-categories',
            'List categories',
            'List categories with page, subcategory and file counts. Omit the namespace from prefix.' . self::MORE,
            ['prefix' => $title] + $this->paging($this->max),
            [],
            $this->listCategories(...),
            Permissions::READ,
            ['legacy' => true, 'output' => Schema::listOut()]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-category-members',
            'Category members',
            'List direct members of a category. Use its bare name and optional kind.' . self::MORE,
            ['category' => $title, 'kind' => Schema::enum(['all', 'page', 'subcat', 'file'])] + $this->paging($this->max),
            ['category'],
            $this->members(...),
            Permissions::READ,
            ['legacy' => true, 'output' => Schema::listOut()]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-category-tree',
            'Category tree',
            'Return the subcategory tree below a category, with member counts. Cycles are detected; large trees are truncated at maxNodes.',
            ['category' => $title, 'depth' => Schema::int(1, 4, 'Default 2.'), 'maxNodes' => Schema::int(1, 300, 'Default 100.')],
            ['category'],
            $this->tree(...),
            Permissions::READ,
            ['output' => Schema::out(['tree' => ['type' => 'object'],
            'nodes' => ['type' => 'integer'],
            'truncated' => ['type' => 'boolean']])]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-empty-categories',
            'Empty categories',
            'List category pages that currently have no members. Follow nextCursor even when items is empty.' . self::MORE,
            $this->paging($this->max),
            [],
            $this->empty(...),
            Permissions::READ,
            ['output' => Schema::listOut()]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-uncategorized-pages',
            'Uncategorized pages',
            'List pages without categories (MediaWiki report). kind selects pages, categories, files or templates.' . self::MORE,
            ['kind' => Schema::enum(['pages', 'categories', 'files', 'templates'])] + $this->paging($this->max),
            [],
            static fn (array $a, ToolContext $c) => $c->report(['pages' => 'Uncategorizedpages', 'categories' => 'Uncategorizedcategories',
                'files' => 'Uncategorizedimages', 'templates' => 'Uncategorizedtemplates'][$a['kind'] ?? 'pages'], $a),
            Permissions::READ,
            ['output' => Schema::listOut()]
        );

        $this->tool(
            $r,
            self::CAT,
            'add-category',
            'Add category',
            'Add a category link to a page. Does nothing when the page already links the category in its wikitext.',
            ['title' => $title, 'revision' => Schema::revision(), 'category' => $title, 'sortKey' => Schema::string(255), 'reason' => Schema::reason()],
            ['title', 'revision', 'category', 'reason'],
            fn (array $a, ToolContext $c) => $this->change($a, $c, true),
            Permissions::EDIT,
            ['idempotent' => true, 'output' => $write]
        );

        $this->tool(
            $r,
            self::CAT,
            'remove-category',
            'Remove category',
            'Remove direct category links from a page. Categories added by templates cannot be removed this way.',
            ['title' => $title, 'revision' => Schema::revision(), 'category' => $title, 'reason' => Schema::reason()],
            ['title', 'revision', 'category', 'reason'],
            fn (array $a, ToolContext $c) => $this->change($a, $c, false),
            Permissions::EDIT,
            ['destructive' => true, 'idempotent' => true, 'output' => $write]
        );
    }

    private function pageCategories(array $a, ToolContext $c): array
    {
        $p = ToolContext::onePage($c->query(['titles' => $a['title'], 'prop' => 'categories', 'cllimit' => 50]));
        $c->checkReadNamespace((int)$p['ns']);
        if (isset($p['missing'])) {
            throw new ToolError('Page missing.');
        }
        $p['categories'] = array_values((array)($p['categories'] ?? []));
        return $p;
    }

    private function listCategories(array $a, ToolContext $c): array
    {
        $params = ['list' => 'allcategories', 'aclimit' => $c->limit($a), 'acprop' => 'size|hidden'];
        if (($a['prefix'] ?? '') !== '') {
            $params['acprefix'] = $a['prefix'];
        }
        return $c->paginate($params, (string)($a['cursor'] ?? ''), static fn (array $d) => [(array)($d['query']['allcategories'] ?? []), []]);
    }

    private function members(array $a, ToolContext $c): array
    {
        $cat = self::bareName($c, $a['category']);
        $params = ['list' => 'categorymembers', 'cmtitle' => 'Category:' . $cat, 'cmprop' => 'ids|title|type', 'cmlimit' => $c->limit($a)];
        if (($a['kind'] ?? 'all') !== 'all') {
            $params['cmtype'] = $a['kind'];
        }
        return $c->paginate(
            $params,
            (string)($a['cursor'] ?? ''),
            static fn (array $d) => [$c->filterReadable((array)($d['query']['categorymembers'] ?? [])), []]
        );
    }

    private function tree(array $a, ToolContext $c): array
    {
        $root = 'Category:' . self::bareName($c, $a['category']);
        $depth = (int)($a['depth'] ?? 2);
        $maxNodes = (int)($a['maxNodes'] ?? 100);
        $children = [];
        $visited = [$root => 0];
        $queue = [[$root, 0]];
        $truncated = false;
        while ($queue) {
            [$node, $level] = array_shift($queue);
            if ($level >= $depth) {
                continue;
            }
            $d = $c->api->read(['action' => 'query', 'list' => 'categorymembers', 'cmtitle' => $node, 'cmtype' => 'subcat', 'cmlimit' => 500]);
            if (isset($d['continue'])) {
                $truncated = true;
            }
            foreach ((array)($d['query']['categorymembers'] ?? []) as $m) {
                $t = (string)($m['title'] ?? '');
                $children[$node][] = $t;
                if (isset($visited[$t])) {
                    continue;
                }
                if (count($visited) >= $maxNodes) {
                    $truncated = true;
                    continue;
                }
                $visited[$t] = $level + 1;
                $queue[] = [$t, $level + 1];
            }
        }
        $info = [];
        foreach (array_chunk(array_keys($visited), 50) as $batch) {
            foreach ((array)($c->query(['titles' => implode('|', $batch), 'prop' => 'categoryinfo'])['pages'] ?? []) as $p) {
                $info[$p['title']] = $p['categoryinfo'] ?? ['size' => 0, 'pages' => 0, 'files' => 0, 'subcats' => 0];
            }
        }
        $build = function (string $node, array $path) use (&$build, $children, $info, $visited): array {
            $out = ['title' => $node, 'counts' => $info[$node] ?? null, 'subcategories' => []];
            foreach ($children[$node] ?? [] as $child) {
                if (in_array($child, $path, true)) {
                    $out['subcategories'][] = ['title' => $child, 'cycle' => true];
                } elseif (isset($visited[$child]) && $visited[$child] === count($path)) {
                    $out['subcategories'][] = $build($child, [...$path, $child]);
                } else {
                    $out['subcategories'][] = ['title' => $child, 'expanded' => false];
                }
            }
            return $out;
        };
        return ['tree' => $build($root, [$root]), 'nodes' => count($visited), 'depth' => $depth, 'truncated' => $truncated];
    }

    private function empty(array $a, ToolContext $c): array
    {
        return $c->paginate(
            ['generator' => 'allpages', 'gapnamespace' => 14, 'gaplimit' => $c->limit($a), 'prop' => 'categoryinfo'],
            (string)($a['cursor'] ?? ''),
            static function (array $d): array {
                $items = [];
                foreach ((array)($d['query']['pages'] ?? []) as $p) {
                    if ((int)($p['categoryinfo']['size'] ?? 0) === 0) {
                        $items[] = ['title' => $p['title'], 'ns' => 14, 'pageid' => $p['pageid'] ?? null];
                    }
                }
                usort($items, static fn ($x, $y) => strcmp($x['title'], $y['title']));
                return [$items, []];
            }
        );
    }

    private function change(array $a, ToolContext $c, bool $add): array
    {
        $cur = $c->currentText($a['title']);
        $c->checkWriteNamespace((int)$cur['page']['ns']);
        if ($a['revision'] !== $cur['revision']) {
            throw new ToolError('Revision changed. Read the page again.');
        }
        $name = self::bareName($c, $a['category']);
        $new = $add
            ? self::addCategory($c, $cur['text'], $name, $a['sortKey'] ?? null)
            : self::removeCategory($c, $cur['text'], $name);
        if ($new === null) {
            if ($add) {
                return ['title' => $cur['page']['title'], 'category' => $name, 'unchanged' => true];
            }
            throw new ToolError('The category is not linked in the wikitext; it may come from a template. Nothing changed.');
        }
        return ['category' => $name, 'unchanged' => false]
            + $c->saveText($cur['page'], $cur['revision'], $cur['timestamp'], $new, $c->reason($a));
    }

    public static function bareName(ToolContext $c, string $name): string
    {
        $name = trim($name);
        if (!str_contains($name, ':')) {
            return $name;
        }
        return $c->stripNamespace($name, 14);
    }

    /** Regex matching [[Category:Name]] links with any category prefix and an optional sort key. */
    public static function linkPattern(ToolContext $c, string $name): string
    {
        $prefixes = array_map(static fn ($p) => str_replace(' ', '[ _]+', preg_quote($p, '/')), $c->namespacePrefixes(14));
        $name = trim(str_replace('_', ' ', $name));
        $first = mb_substr($name, 0, 1);
        $words = preg_split('/ +/', mb_substr($name, 1)) ?: [];
        $nameRe = '(?:' . preg_quote(mb_strtoupper($first), '/') . '|' . preg_quote(mb_strtolower($first), '/') . ')'
            . implode('[ _]+', array_map(static fn ($w) => preg_quote($w, '/'), $words));
        return '\[\[[ _]*(?i:' . implode('|', $prefixes) . ')[ _]*:[ _]*' . $nameRe . '[ _]*(?:\|[^\]]*)?\]\]';
    }

    /** Returns the new text, or null when the category is already linked. */
    public static function addCategory(ToolContext $c, string $text, string $name, ?string $sortKey): ?string
    {
        if (preg_match('/' . self::linkPattern($c, $name) . '/u', $text)) {
            return null;
        }
        $prefix = $c->namespaceName(14) ?: 'Category';
        $link = '[[' . $prefix . ':' . $name . ($sortKey !== null ? '|' . str_replace(['[', ']', '|'], '', $sortKey) : '') . ']]';
        return rtrim($text, "\n") . "\n" . $link;
    }

    /** Returns the new text, or null when no direct link was found. */
    public static function removeCategory(ToolContext $c, string $text, string $name): ?string
    {
        $link = self::linkPattern($c, $name);
        $count = 0;
        $new = preg_replace('/^[ \t]*' . $link . '[ \t]*\R?/mu', '', $text, -1, $n1);
        $new = preg_replace('/' . $link . '/u', '', (string)$new, -1, $n2);
        $count = $n1 + $n2;
        return $count > 0 ? rtrim((string)$new, "\n") . (str_ends_with($text, "\n") ? "\n" : '') : null;
    }
}
