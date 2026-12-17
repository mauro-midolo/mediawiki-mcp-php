<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tools\Catalog;

use MediaWikiMcp\Auth\Permissions;
use MediaWikiMcp\Tools\Schema;
use MediaWikiMcp\Tools\ToolContext;
use MediaWikiMcp\Tools\ToolError;
use MediaWikiMcp\Tools\ToolRegistry;

/** Permission inspection and the two-step single-page deletion. */
final class AdminTools extends ToolGroup
{
    private const CAT = 'admin';

    public function register(ToolRegistry $r): void
    {
        $title = Schema::title();
        $why = ['reason' => Schema::reason()];

        $this->tool(
            $r,
            self::CAT,
            'check-permissions',
            'Check permissions',
            'Check effective bot permissions without writing.',
            [],
            [],
            $this->permissions(...),
            Permissions::READ,
            ['legacy' => true, 'output' => Schema::out([
                'user' => ['type' => 'string'], 'rights' => ['type' => 'array'], 'deleteRight' => ['type' => 'boolean'],
            'enabledTools' => ['type' => 'array'],
            'effectivePermissions' => ['type' => 'array']])]
        );

        $this->tool(
            $r,
            self::CAT,
            'prepare-delete',
            'Prepare deletion',
            'Show the user the title, revision and reason. Wait for fresh explicit approval before delete-page.',
            ['title' => $title] + $why,
            ['title', 'reason'],
            $this->delete(...),
            Permissions::DELETE,
            ['legacy' => true,
            'output' => Schema::out(['ticket' => ['type' => 'string'],
            'revision' => ['type' => 'integer']])]
        );

        $this->tool(
            $r,
            self::CAT,
            'delete-page',
            'Delete page',
            'Delete one page only after explicit confirmation. Copy title, reason, revision and ticket from prepare-delete. Never retry automatically.',
            ['title' => $title, 'revision' => Schema::revision()] + $why + ['ticket' => Schema::ticket(), 'confirmed' => Schema::confirmed()],
            ['title', 'revision', 'reason', 'ticket', 'confirmed'],
            $this->delete(...),
            Permissions::DELETE,
            ['legacy' => true, 'destructive' => true, 'output' => Schema::out(['result' => ['type' => 'string'], 'logid' => ['type' => 'integer']])]
        );
    }

    private function permissions(array $a, ToolContext $c): array
    {
        $user = $c->api->userInfo();
        $wikiRights = (array)($user['rights'] ?? []);
        $rights = array_values(array_intersect(['read', 'edit', 'createpage', 'move', 'upload', 'delete'], $wikiRights));
        $effective = array_values(array_filter($c->principal->permissions, static function (string $perm) use ($wikiRights): bool {
            return array_diff(Permissions::WIKI_RIGHTS[$perm] ?? [], $wikiRights) === [];
        }));
        return [
            'user' => (string)($user['name'] ?? ''),
            'anonymous' => isset($user['anon']),
            'rights' => $rights,
            'deleteRight' => in_array('delete', $rights, true),
            'enabledTools' => array_map(static fn ($t) => $t->name, $c->registry->visible($c->principal)),
            'principal' => ['name' => $c->principal->name, 'kind' => $c->principal->kind, 'profile' => $c->principal->profile],
            'mcpPermissions' => $c->principal->permissions,
            'effectivePermissions' => $effective,
            'namespaces' => ['read' => $c->config->get('namespaces.read') ?? 'all', 'write' => $c->config->array('namespaces.write')],
        ];
    }

    private function delete(array $a, ToolContext $c): array
    {
        $p = $c->page($a['title']);
        $c->checkWriteNamespace((int)$p['ns']);
        if (empty($p['pageid']) || empty($p['lastrevid'])) {
            throw new ToolError('Page missing.');
        }
        if (isset($a['revision']) && $a['revision'] !== $p['lastrevid']) {
            throw new ToolError('Revision changed. Read the page again.');
        }
        $rights = (array)($c->api->userInfo()['rights'] ?? []);
        if (!in_array('delete', $rights, true)) {
            throw new ToolError('Bot lacks delete permission.');
        }
        $main = $c->mainPage();
        if ($main === '' || $main === $p['title'] || ($p['protection'] ?? null) !== []) {
            throw new ToolError('Homepage, protected page or unknown configuration.');
        }
        $snapshot = ['title' => $p['title'], 'pageid' => $p['pageid'], 'revision' => $p['lastrevid'], 'reason' => $a['reason']];
        if ($c->tool === 'prepare-delete') {
            $t = $c->tickets->issue('delete', $c->principal->id(), $snapshot);
            return $snapshot + $t + ['notice' => 'No deletion performed. Ask for explicit confirmation for this page.'];
        }
        if ($a['title'] !== $p['title'] || !$c->tickets->isValid($a['ticket'], 'delete', $c->principal->id(), $snapshot)) {
            throw new ToolError('Invalid or expired preview. Run prepare-delete again.');
        }
        if (!$c->tickets->consume($a['ticket'])) {
            throw new ToolError('Confirmation ticket already used or ticket storage unavailable. Run prepare-delete again.');
        }
        return $c->writeResult('delete', ['pageid' => $p['pageid'], 'reason' => $c->reason($a)]);
    }
}
