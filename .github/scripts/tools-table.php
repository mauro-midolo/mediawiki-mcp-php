<?php

/*
 * Prints the Markdown tool reference generated from the tool registry, so the
 * documentation always matches the code: php .github/scripts/tools-table.php
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';

use MediaWikiMcp\Config\Config;
use MediaWikiMcp\Tools\ToolRegistry;

$config = new Config(['enabled' => true, 'api' => 'https://wiki.example.org/w/api.php', 'endpoint' => 'https://wiki.example.org/mcp/index.php',
    'bot_user' => 'Bot@MCP', 'bot_password' => 'x', 'token_sha256' => str_repeat('a', 64)], sys_get_temp_dir());
$registry = ToolRegistry::create($config);
$titles = ['pages' => 'Pages', 'search' => 'Search', 'categories' => 'Categories', 'history' => 'History and revisions',
    'files' => 'Files', 'maintenance' => 'Analysis and maintenance', 'templates' => 'Templates', 'batch' => 'Batch operations',
    'admin' => 'Permissions and deletion'];
$switch = ['read' => '—', 'edit' => 'allow_write', 'move' => 'allow_write', 'upload' => 'allow_upload',
    'restore' => 'allow_write + allow_restore', 'delete' => 'allow_delete'];
$groups = [];
foreach ($registry->all() as $t) {
    $groups[$t->category][] = $t;
}
$mode = $argv[1] ?? 'full';
foreach ($titles as $cat => $title) {
    echo "### $title\n\n| Tool | Permission | Since | Description |\n| --- | --- | --- | --- |\n";
    foreach ($groups[$cat] ?? [] as $t) {
        $props = array_keys((array)$t->inputSchema['properties']);
        $required = $t->inputSchema['required'];
        $args = array_map(static fn ($p) => in_array($p, $required, true) ? "**$p**" : $p, $props);
        $desc = str_replace('|', '\|', $t->description);
        if ($mode === 'full') {
            $desc .= $args ? '<br>Inputs: ' . implode(', ', $args) : '';
        }
        $perm = $t->permission . ($switch[$t->permission] !== '—' ? ' (' . $switch[$t->permission] . ')' : '');
        printf("| `%s` | %s | %s | %s |\n", $t->name, $perm, $t->legacy ? '1.0.0' : '1.' . sinceMinor($t->category, $t->name), $desc);
    }
    echo "\n";
}
fwrite(STDERR, count($registry->all()) . " tools\n");

function sinceMinor(string $category, string $name): string
{
    return match (true) {
        $category === 'batch' => '5.0',
        default => '2.0',
    };
}
