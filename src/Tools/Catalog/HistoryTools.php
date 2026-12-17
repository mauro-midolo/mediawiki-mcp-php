<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tools\Catalog;

use MediaWikiMcp\Auth\Permissions;
use MediaWikiMcp\Tools\Schema;
use MediaWikiMcp\Tools\ToolContext;
use MediaWikiMcp\Tools\ToolError;
use MediaWikiMcp\Tools\ToolRegistry;

/** Revisions, diffs, contributions and restoration. */
final class HistoryTools extends ToolGroup
{
    private const CAT = 'history';

    public function __construct(private readonly int $max)
    {
    }

    public function register(ToolRegistry $r): void
    {
        $title = Schema::title();
        $rev = Schema::int(1);
        $user = Schema::title(85, 'User name without the User: prefix.');

        $this->tool(
            $r,
            self::CAT,
            'get-page-history',
            'Page history',
            'Read the 20 latest revisions of a page.',
            ['title' => $title],
            ['title'],
            $this->history(...),
            Permissions::READ,
            ['legacy' => true,
            'output' => Schema::out(['title' => ['type' => 'string'],
            'revisions' => ['type' => 'array']])]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-recent-changes',
            'Recent changes',
            'Read the latest 20 edits and creations in the main namespace. Optional filters: namespace, type, user, limit and cursor.',
            ['namespace' => Schema::namespace(), 'type' => Schema::enum(['edit', 'new', 'log', 'edit|new']), 'user' => $user]
                + $this->paging($this->max),
            [],
            $this->recent(...),
            Permissions::READ,
            ['legacy' => true,
            'output' => Schema::out(['changes' => ['type' => 'array'],
            'nextCursor' => ['type' => ['string',
            'null']]])]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-revision',
            'Read revision',
            'Read the wikitext and metadata of a specific revision ID. Use part for long content.',
            ['revision' => $rev, 'part' => Schema::part()],
            ['revision'],
            $this->revision(...),
            Permissions::READ,
            ['output' => Schema::out(['title' => ['type' => 'string'], 'revision' => ['type' => 'integer'], 'text' => ['type' => 'string']])]
        );

        $this->tool(
            $r,
            self::CAT,
            'compare-revisions',
            'Compare revisions',
            'Compare two revisions of the same page. Omit toRevision for the current one. Use the older revision as fromRevision for a restore preview.',
            ['title' => $title, 'fromRevision' => $rev, 'toRevision' => $rev, 'part' => $rev],
            ['title', 'fromRevision'],
            $this->compare(...),
            Permissions::READ,
            ['legacy' => true,
            'output' => Schema::out(['diff' => ['type' => 'string'],
            'part' => ['type' => 'integer'],
            'parts' => ['type' => 'integer']])]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-user-contributions',
            'User contributions',
            'List edits by a user, newest first, optionally limited to a namespace and an ISO 8601 date range.' . self::MORE,
            ['user' => $user, 'namespace' => Schema::namespace(), 'from' => Schema::timestamp('Oldest timestamp.'),
                'to' => Schema::timestamp('Newest timestamp.')] + $this->paging($this->max),
            ['user'],
            $this->contributions(...),
            Permissions::READ,
            ['output' => Schema::listOut()]
        );

        $this->tool(
            $r,
            self::CAT,
            'get-page-contributors',
            'Page contributors',
            'List registered users who edited a page and the number of anonymous contributors.' . self::MORE,
            ['title' => $title] + $this->paging($this->max),
            ['title'],
            $this->contributors(...),
            Permissions::READ,
            ['output' => Schema::listOut(['anonymousContributors' => ['type' => 'integer']])]
        );

        $this->tool(
            $r,
            self::CAT,
            'restore-revision',
            'Restore revision',
            'Require fresh explicit user approval. Copy restorePreview fields from compare-revisions and add reason and confirmed=true. Preserve history. Never retry automatically.',
            ['title' => $title, 'revision' => $rev, 'targetRevision' => $rev, 'ticket' => Schema::ticket(),
                'reason' => Schema::reason(), 'confirmed' => Schema::confirmed()],
            ['title', 'revision', 'targetRevision', 'ticket', 'reason', 'confirmed'],
            $this->compare(...),
            Permissions::RESTORE,
            ['legacy' => true, 'destructive' => true, 'output' => Schema::out(['title' => ['type' => 'string'],
            'newRevision' => ['type' => ['integer',
            'null']]])]
        );
    }

    private function history(array $a, ToolContext $c): array
    {
        $p = ToolContext::onePage($c->query(['titles' => $a['title'], 'prop' => 'revisions', 'rvprop' => 'ids|timestamp|user|comment', 'rvlimit' => 20]));
        $c->checkReadNamespace((int)$p['ns']);
        if (isset($p['missing'])) {
            throw new ToolError('Page missing.');
        }
        return $p;
    }

    private function recent(array $a, ToolContext $c): array
    {
        $ns = (int)($a['namespace'] ?? 0);
        $c->checkReadNamespace($ns);
        $params = ['list' => 'recentchanges', 'rcnamespace' => $ns, 'rctype' => $a['type'] ?? 'edit|new',
            'rcprop' => 'title|ids|timestamp|user|comment', 'rclimit' => $c->limit($a)];
        if (isset($a['user'])) {
            $params['rcuser'] = $a['user'];
        }
        $out = $c->paginate($params, (string)($a['cursor'] ?? ''), static fn (array $d) => [(array)($d['query']['recentchanges'] ?? []), []]);
        return ['changes' => $out['items'], 'nextCursor' => $out['nextCursor']];
    }

    private function revision(array $a, ToolContext $c): array
    {
        $q = $c->query(['revids' => $a['revision'], 'prop' => 'revisions|info', 'inprop' => 'url',
            'rvprop' => 'ids|timestamp|user|comment|content|size|sha1', 'rvslots' => 'main']);
        if (!empty($q['badrevids'])) {
            throw new ToolError('Revision not found.');
        }
        $p = ToolContext::onePage($q);
        $c->checkReadNamespace((int)$p['ns']);
        $r = $p['revisions'][0] ?? null;
        if (!is_array($r)) {
            throw new ToolError('Revision not found.');
        }
        $slot = $r['slots']['main'] ?? [];
        if (isset($slot['texthidden']) || !is_string($slot['content'] ?? null)) {
            throw new ToolError('The content of this revision is hidden or unavailable.');
        }
        $chunk = $c->chunk($slot['content'], (int)($a['part'] ?? 1));
        return ['title' => $p['title'], 'ns' => $p['ns'], 'pageid' => $p['pageid'] ?? null, 'revision' => $r['revid'],
            'parentRevision' => $r['parentid'] ?? null, 'currentRevision' => $p['lastrevid'] ?? null,
            'timestamp' => $r['timestamp'] ?? null, 'user' => $r['user'] ?? null, 'comment' => $r['comment'] ?? null,
            'size' => $r['size'] ?? null, 'sha1' => $r['sha1'] ?? null, 'url' => $p['fullurl'] ?? null] + $chunk;
    }

    private function contributions(array $a, ToolContext $c): array
    {
        $params = ['list' => 'usercontribs', 'ucuser' => $a['user'], 'uclimit' => $c->limit($a),
            'ucprop' => 'ids|title|timestamp|comment|size|sizediff|flags'];
        if (isset($a['namespace'])) {
            $c->checkReadNamespace((int)$a['namespace']);
            $params['ucnamespace'] = $a['namespace'];
        }
        // Default direction is "older": ucstart is the newest bound, ucend the oldest.
        if (isset($a['to'])) {
            $params['ucstart'] = $a['to'];
        }
        if (isset($a['from'])) {
            $params['ucend'] = $a['from'];
        }
        return $c->paginate($params, (string)($a['cursor'] ?? ''), static fn (array $d) => [$c->filterReadable((array)($d['query']['usercontribs'] ?? [])), []]);
    }

    private function contributors(array $a, ToolContext $c): array
    {
        $p = $c->existingPage($a['title']);
        return $c->paginate(
            ['pageids' => $p['pageid'], 'prop' => 'contributors', 'pclimit' => $c->limit($a)],
            (string)($a['cursor'] ?? ''),
            static function (array $d): array {
                $page = $d['query']['pages'][0] ?? [];
                return [(array)($page['contributors'] ?? []), ['anonymousContributors' => (int)($page['anoncontributors'] ?? 0)]];
            }
        ) + ['title' => $p['title']];
    }

    /** compare-revisions and restore-revision share the eligibility rules. */
    private function compare(array $a, ToolContext $c): array
    {
        $p = $c->existingPage($a['title']);
        $restore = $c->tool === 'restore-revision';
        $current = (int)$p['lastrevid'];
        $old = $restore ? $a['targetRevision'] : $a['fromRevision'];
        $new = $restore ? $a['revision'] : ($a['toRevision'] ?? $current);
        if ($old === $new) {
            throw new ToolError('Choose two different revisions.');
        }
        $restoreTool = $c->registry->get('restore-revision');
        $eligible = in_array((int)$p['ns'], $c->config->array('namespaces.write'), true)
            && ($p['contentmodel'] ?? '') === 'wikitext' && ($p['protection'] ?? null) === []
            && $current === $new && $old < $current
            && $restoreTool !== null && $c->registry->isVisible($restoreTool, $c->principal);
        $snapshot = [$p['title'], $p['pageid'], $current, $old];

        if ($restore) {
            if (!$eligible || $a['title'] !== $p['title'] || !$c->tickets->isValid($a['ticket'], 'restore', $c->principal->id(), $snapshot)) {
                throw new ToolError('Page changed, protected, ineligible or preview expired. Run compare-revisions again.');
            }
            $home = $c->mainPage();
            if ($home === '' || $home === $p['title']) {
                throw new ToolError('Invalid homepage, identity or token.');
            }
            $c->requireWikiRights(Permissions::RESTORE);
            if (!$c->tickets->consume($a['ticket'])) {
                throw new ToolError('Confirmation ticket already used or ticket storage unavailable. Run compare-revisions again.');
            }
            $out = $c->writeResult('edit', ['pageid' => $p['pageid'], 'undo' => $current, 'undoafter' => $old,
                'baserevid' => $current, 'nocreate' => 1, 'summary' => '[Wiki MCP] Restore revision ' . $old . ' · ' . $a['reason']]);
            return ['title' => $p['title'], 'targetRevision' => $old, 'previousRevision' => $current,
                'newRevision' => $out['newrevid'] ?? null, 'unchanged' => isset($out['nochange'])];
        }

        $cmp = $c->api->read(['action' => 'compare', 'fromrev' => $old, 'torev' => $new, 'prop' => 'ids|title|diff'])['compare'] ?? [];
        if (
            ($cmp['fromid'] ?? null) !== $p['pageid'] || ($cmp['toid'] ?? null) !== $p['pageid']
            || ($cmp['fromrevid'] ?? null) !== $old || ($cmp['torevid'] ?? null) !== $new || !is_string($cmp['body'] ?? null)
        ) {
            throw new ToolError('Revisions unavailable or from another page.');
        }
        $html = $cmp['body'];
        $chunk = $c->chunk(ToolContext::diffToText($html), (int)($a['part'] ?? 1));
        $r = ['title' => $p['title'], 'fromRevision' => $old, 'toRevision' => $new, 'currentRevision' => $current,
            'part' => $chunk['part'], 'parts' => $chunk['parts'], 'diff' => $chunk['text'], 'direction' => '- before, + after'];
        if ($eligible && $html !== '' && $chunk['part'] === $chunk['parts']) {
            $home = $c->mainPage();
            if ($home !== '' && $home !== $p['title']) {
                $t = $c->tickets->issue('restore', $c->principal->id(), $snapshot);
                $r['restorePreview'] = ['title' => $p['title'], 'revision' => $current, 'targetRevision' => $old, 'ticket' => $t['ticket']];
                $r['expiresUTC'] = $t['expiresUTC'];
                $r['notice'] = 'No changes made. Restoring will revert later edits. Request explicit approval.';
            }
        }
        return $r;
    }
}
