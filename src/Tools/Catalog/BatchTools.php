<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tools\Catalog;

use MediaWikiMcp\Auth\Permissions;
use MediaWikiMcp\Config\Config;
use MediaWikiMcp\Tools\Schema;
use MediaWikiMcp\Tools\ToolContext;
use MediaWikiMcp\Tools\ToolError;
use MediaWikiMcp\Tools\ToolRegistry;

/**
 * Multi-page operations.
 *
 * Every batch write is a two-step flow: a call without ticket returns a
 * preview (diffs) and a single-use ticket bound to the exact planned changes
 * and base revisions; the change runs only when the same call is repeated
 * with that ticket and confirmed=true. Pages that changed in between
 * invalidate the ticket. Mass deletion is deliberately not offered.
 */
final class BatchTools extends ToolGroup
{
    private const CAT = 'batch';
    private const OPS = ['replace', 'append', 'prepend', 'replace-text', 'add-category', 'remove-category'];

    public function __construct(private readonly Config $config)
    {
    }

    public function register(ToolRegistry $r): void
    {
        $maxItems = $this->config->int('limits.batch_max_items', 10);
        $maxFetch = $this->config->int('limits.batch_fetch_max_items', 20);
        $maxText = $this->config->int('limits.max_text_chars', 120000);
        $title = Schema::title();
        $edit = Schema::object([
            'title' => $title,
            'revision' => Schema::revision('Optional expected current revision.'),
            'operation' => Schema::enum(self::OPS),
            'text' => Schema::text($maxText, 'For replace, append and prepend.'),
            'search' => Schema::text(10000, 'For replace-text: literal text to find.'),
            'replace' => Schema::text(10000, 'For replace-text: replacement.', 0),
            'replaceAll' => Schema::bool('For replace-text.'),
            'category' => $title,
            'sortKey' => Schema::string(255),
        ], ['title', 'operation']);
        $edits = Schema::arrayOf($edit, 1, $maxItems, false);
        $titles = Schema::arrayOf($title, 1, $maxItems);
        $confirm = ['reason' => Schema::reason(), 'ticket' => Schema::ticket(), 'confirmed' => Schema::confirmed()];
        $out = Schema::out(['executed' => ['type' => 'boolean'], 'items' => ['type' => 'array'],
            'ticket' => ['type' => ['string', 'null']], 'summary' => ['type' => 'object']]);

        $this->tool(
            $r,
            self::CAT,
            'batch-fetch',
            'Read several pages',
            'Read the wikitext of up to ' . $maxFetch . ' pages in one request. Text is truncated at maxChars per page.',
            ['titles' => Schema::arrayOf($title, 1, $maxFetch), 'maxChars' => Schema::int(100, $this->config->int('limits.chunk_chars', 12000))],
            ['titles'],
            $this->fetch(...),
            Permissions::READ,
            ['output' => Schema::out(['items' => ['type' => 'array']])]
        );

        $this->tool(
            $r,
            self::CAT,
            'batch-preview',
            'Preview batch edit',
            'Preview up to ' . $maxItems . ' page edits (replace, append, prepend, replace-text, add-category, remove-category) without saving. Returns diffs and, for editors, a ticket for batch-update.',
            ['edits' => $edits],
            ['edits'],
            fn (array $a, ToolContext $c) => $this->preview($c, $a['edits']),
            Permissions::READ,
            ['output' => $out]
        );

        $this->tool(
            $r,
            self::CAT,
            'batch-update',
            'Apply batch edit',
            'Apply the edits previewed by batch-preview. Without ticket it only returns the preview. Show the diffs to the user, wait for explicit approval, then call again with ticket, reason and confirmed=true. Never retry automatically.',
            ['edits' => $edits] + $confirm,
            ['edits', 'reason'],
            fn (array $a, ToolContext $c) => $this->apply($c, $a['edits'], $a),
            Permissions::EDIT,
            ['destructive' => true, 'output' => $out]
        );

        $this->tool(
            $r,
            self::CAT,
            'batch-add-category',
            'Add category to pages',
            'Add a category to up to ' . $maxItems . ' pages. Without ticket it returns a preview; repeat with ticket and confirmed=true after explicit approval.',
            ['titles' => $titles, 'category' => $title, 'sortKey' => Schema::string(255)] + $confirm,
            ['titles', 'category', 'reason'],
            fn (array $a, ToolContext $c) => $this->apply($c, self::categoryEdits($a, 'add-category'), $a),
            Permissions::EDIT,
            ['idempotent' => true, 'output' => $out]
        );

        $this->tool(
            $r,
            self::CAT,
            'batch-remove-category',
            'Remove category from pages',
            'Remove a category link from up to ' . $maxItems . ' pages. Without ticket it returns a preview; repeat with ticket and confirmed=true after explicit approval.',
            ['titles' => $titles, 'category' => $title] + $confirm,
            ['titles', 'category', 'reason'],
            fn (array $a, ToolContext $c) => $this->apply($c, self::categoryEdits($a, 'remove-category'), $a),
            Permissions::EDIT,
            ['destructive' => true, 'idempotent' => true, 'output' => $out]
        );
    }

    /** @return list<array<string, mixed>> */
    private static function categoryEdits(array $a, string $op): array
    {
        return array_map(static fn ($t) => ['title' => $t, 'operation' => $op, 'category' => $a['category']]
            + (isset($a['sortKey']) ? ['sortKey' => $a['sortKey']] : []), $a['titles']);
    }

    private function fetch(array $a, ToolContext $c): array
    {
        $max = (int)($a['maxChars'] ?? 4000);
        $q = $c->query(['titles' => implode('|', $a['titles']), 'prop' => 'info|revisions', 'rvprop' => 'content|ids|timestamp',
            'rvslots' => 'main', 'inprop' => 'url']);
        $byTitle = [];
        foreach ((array)($q['pages'] ?? []) as $p) {
            $byTitle[$p['title']] = $p;
        }
        $map = self::normalisation($q);
        $items = [];
        foreach ($a['titles'] as $requested) {
            $p = $byTitle[$map[$requested] ?? $requested] ?? null;
            if ($p === null || isset($p['invalid'])) {
                $items[] = ['requested' => $requested, 'exists' => false, 'error' => 'Invalid title.'];
                continue;
            }
            if (!$c->canRead((int)$p['ns'])) {
                $items[] = ['requested' => $requested, 'title' => $p['title'], 'exists' => false, 'error' => 'Namespace not accessible.'];
                continue;
            }
            $rev = $p['revisions'][0] ?? null;
            $text = $rev['slots']['main']['content'] ?? null;
            if (isset($p['missing']) || !is_string($text)) {
                $items[] = ['requested' => $requested, 'title' => $p['title'], 'exists' => false];
                continue;
            }
            $items[] = ['requested' => $requested, 'title' => $p['title'], 'exists' => true, 'revision' => $rev['revid'] ?? null,
                'timestamp' => $rev['timestamp'] ?? null, 'length' => mb_strlen($text), 'truncated' => mb_strlen($text) > $max,
                'text' => mb_substr($text, 0, $max), 'url' => $p['fullurl'] ?? null];
        }
        return ['items' => $items];
    }

    /** @return array<string, string> requested title => resulting title (normalised, redirects not followed). */
    private static function normalisation(array $q): array
    {
        $map = [];
        foreach ((array)($q['normalized'] ?? []) as $n) {
            $map[(string)$n['from']] = (string)$n['to'];
        }
        return $map;
    }

    /**
     * Computes the planned new text for every edit from the current revisions.
     *
     * @param list<array<string, mixed>> $edits
     * @return list<array<string, mixed>>
     */
    private function plan(ToolContext $c, array $edits): array
    {
        $titles = array_values(array_unique(array_map(static fn ($e) => $e['title'], $edits)));
        if (count($titles) !== count($edits)) {
            throw new ToolError('Each page may appear only once per batch.');
        }
        $q = $c->query(['titles' => implode('|', $titles), 'prop' => 'info|revisions', 'inprop' => 'protection',
            'rvprop' => 'content|ids|timestamp', 'rvslots' => 'main'], false);
        $byTitle = [];
        foreach ((array)($q['pages'] ?? []) as $p) {
            $byTitle[$p['title']] = $p;
        }
        $map = self::normalisation($q);
        $plan = [];
        foreach ($edits as $e) {
            $item = ['title' => $e['title'], 'operation' => $e['operation']];
            try {
                $p = $byTitle[$map[$e['title']] ?? $e['title']] ?? null;
                if ($p === null || isset($p['invalid'])) {
                    throw new ToolError('Invalid title.');
                }
                $item['title'] = $p['title'];
                $c->checkReadNamespace((int)$p['ns']);
                $c->checkWriteNamespace((int)$p['ns']);
                $rev = $p['revisions'][0] ?? null;
                $text = $rev['slots']['main']['content'] ?? null;
                if (isset($p['missing']) || !is_string($text)) {
                    throw new ToolError('Page missing.');
                }
                $item['pageid'] = $p['pageid'];
                $item['baseRevision'] = (int)$rev['revid'];
                $item['baseTimestamp'] = (string)($rev['timestamp'] ?? '');
                if (isset($e['revision']) && $e['revision'] !== $item['baseRevision']) {
                    throw new ToolError('Revision changed. Read the page again.');
                }
                $new = $this->apply1($c, $text, $e);
                $item['status'] = $new === null || $new === $text ? 'unchanged' : 'changed';
                $item['bytesBefore'] = strlen($text);
                $item['bytesAfter'] = strlen($new ?? $text);
                $item['newText'] = $new ?? $text;
                $item['page'] = $p;
            } catch (ToolError $ex) {
                $item['status'] = 'error';
                $item['error'] = $ex->getMessage();
            }
            $plan[] = $item;
        }
        return $plan;
    }

    /** Returns the new text, or null when the operation is a no-op. */
    private function apply1(ToolContext $c, string $text, array $e): ?string
    {
        $need = static function (string $field) use ($e): mixed {
            if (!array_key_exists($field, $e)) {
                throw new ToolError("Missing $field for operation {$e['operation']}.");
            }
            return $e[$field];
        };
        switch ($e['operation']) {
            case 'replace':
                return $need('text');
            case 'append':
                return $text . $need('text');
            case 'prepend':
                return $need('text') . $text;
            case 'replace-text':
                [$new, $count] = PageTools::replace($text, $need('search'), $need('replace'), $e['replaceAll'] ?? false, true);
                if ($count === 0) {
                    throw new ToolError('Text not found.');
                }
                return $new;
            case 'add-category':
                return CategoryTools::addCategory($c, $text, CategoryTools::bareName($c, $need('category')), $e['sortKey'] ?? null);
            case 'remove-category':
                $new = CategoryTools::removeCategory($c, $text, CategoryTools::bareName($c, $need('category')));
                if ($new === null) {
                    throw new ToolError('Category not linked in the wikitext.');
                }
                return $new;
        }
        throw new ToolError('Unknown operation.');
    }

    /** @param list<array<string, mixed>> $plan */
    private static function snapshot(array $plan): array
    {
        $s = [];
        foreach ($plan as $i) {
            if (($i['status'] ?? '') === 'changed') {
                $s[] = [$i['pageid'], $i['baseRevision'], hash('sha256', $i['newText'])];
            }
        }
        return $s;
    }

    private function preview(ToolContext $c, array $edits, bool $forUpdate = false): array
    {
        $plan = $this->plan($c, $edits);
        $items = [];
        foreach ($plan as $i) {
            $row = array_intersect_key($i, array_flip(['title', 'operation', 'status', 'error', 'baseRevision', 'bytesBefore', 'bytesAfter']));
            if ($i['status'] === 'changed') {
                $diff = $c->previewDiff($i['baseRevision'], $i['newText']);
                $row['diff'] = mb_substr($diff, 0, 4000);
                $row['diffTruncated'] = mb_strlen($diff) > 4000;
            }
            $items[] = $row;
        }
        $snapshot = self::snapshot($plan);
        $tool = $c->registry->get('batch-update');
        $canEdit = $c->principal->can(Permissions::EDIT) && ($forUpdate || ($tool !== null && $c->registry->isVisible($tool, $c->principal)));
        $ticket = $snapshot !== [] && $canEdit ? $c->tickets->issue('batch', $c->principal->id(), $snapshot) : null;
        return [
            'executed' => false,
            'items' => $items,
            'summary' => self::summary($items),
            'ticket' => $ticket['ticket'] ?? null,
            'expiresUTC' => $ticket['expiresUTC'] ?? null,
            'notice' => 'Nothing was saved. Show these changes to the user and wait for explicit approval before applying them.',
        ];
    }

    private function apply(ToolContext $c, array $edits, array $a): array
    {
        if (!isset($a['ticket'])) {
            return $this->preview($c, $edits, true);
        }
        if (($a['confirmed'] ?? false) !== true) {
            throw new ToolError('confirmed=true is required together with the ticket.');
        }
        $plan = $this->plan($c, $edits);
        $snapshot = self::snapshot($plan);
        if ($snapshot === [] || !$c->tickets->isValid($a['ticket'], 'batch', $c->principal->id(), $snapshot)) {
            throw new ToolError('Pages changed, preview expired or edits differ from the preview. Run the preview again.');
        }
        $c->requireWikiRights(Permissions::EDIT);
        if (!$c->tickets->consume($a['ticket'])) {
            throw new ToolError('Confirmation ticket already used or ticket storage unavailable. Run the preview again.');
        }
        $items = [];
        foreach ($plan as $i) {
            $row = array_intersect_key($i, array_flip(['title', 'operation', 'status', 'error', 'baseRevision']));
            if ($i['status'] === 'changed') {
                try {
                    $r = $c->saveText($i['page'], $i['baseRevision'], $i['baseTimestamp'], $i['newText'], $c->reason($a));
                    $row['status'] = isset($r['nochange']) ? 'unchanged' : 'saved';
                    $row['newRevision'] = $r['newrevid'] ?? null;
                } catch (ToolError $e) {
                    $row['status'] = 'failed';
                    $row['error'] = $e->getMessage();
                }
            }
            $items[] = $row;
        }
        return ['executed' => true, 'items' => $items, 'summary' => self::summary($items), 'ticket' => null,
            'notice' => 'Check failed items individually. Do not repeat the batch automatically.'];
    }

    /** @param list<array<string, mixed>> $items */
    private static function summary(array $items): array
    {
        $s = [];
        foreach ($items as $i) {
            $s[$i['status']] = ($s[$i['status']] ?? 0) + 1;
        }
        return $s + ['total' => count($items)];
    }
}
