<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tests\Live;

use MediaWikiMcp\Core\Application;
use MediaWikiMcp\Tests\Support\McpTestCase;

/**
 * Optional suite against a disposable local MediaWiki (see docs/CONTRIBUTING
 * and .github/workflows/ci.yml). It creates, edits and deletes pages, so it
 * refuses to run unless the API is on a loopback address.
 *
 *   MEDIAWIKI_MCP_LIVE_API=http://127.0.0.1:8089/api.php
 *   MEDIAWIKI_MCP_LIVE_BOT_USER=Admin@MCP
 *   MEDIAWIKI_MCP_LIVE_BOT_PASSWORD=...
 *   vendor/bin/phpunit --testsuite live
 */
final class LiveMediaWikiTest extends McpTestCase
{
    private string $p;

    protected function setUp(): void
    {
        parent::setUp();
        $api = (string)getenv('MEDIAWIKI_MCP_LIVE_API');
        if ($api === '') {
            $this->markTestSkipped('MEDIAWIKI_MCP_LIVE_API not set');
        }
        if (!preg_match('~^https?://(127\.0\.0\.1|localhost|\[::1\])(:\d+)?/~', $api)) {
            $this->fail('The live suite only runs against a local disposable wiki.');
        }
        $this->p = 'McpLive' . substr(bin2hex(random_bytes(3)), 0, 6);
        $this->overrides = $this->allowAll() + [
            'api' => $api,
            'bot_user' => (string)getenv('MEDIAWIKI_MCP_LIVE_BOT_USER'),
            'bot_password' => (string)getenv('MEDIAWIKI_MCP_LIVE_BOT_PASSWORD'),
            'http' => ['allow_insecure_loopback' => str_starts_with($api, 'http://'), 'timeout' => 30],
            'namespaces' => ['write' => [0, 10, 14]],
            'rate_limit' => ['enabled' => false],
            'maxlag' => 0,
        ];
    }

    protected function app(array $overrides = []): Application
    {
        return new Application($this->config($overrides), null, fn () => $this->now);
    }

    public function testEveryToolAgainstRealMediaWiki(): void
    {
        $p = $this->p;
        $this->now = time();
        $perm = $this->good('check-permissions');
        $this->assertContains('edit', $perm['effectivePermissions']);

        // Fixtures.
        $this->good('create-page', ['title' => "Template:{$p}Box", 'text' => "<div>{{{name}}}</div>[[Categoria:{$p}Template]]", 'reason' => 'live']);
        $this->good('create-page', ['title' => "Categoria:{$p}Padre", 'text' => 'Padre', 'reason' => 'live']);
        $this->good('create-page', ['title' => "Categoria:{$p}Figlia", 'text' => "Figlia [[Categoria:{$p}Padre]]", 'reason' => 'live']);
        $this->good('create-page', ['title' => "Categoria:{$p}Vuota", 'text' => 'Vuota', 'reason' => 'live']);
        $text = "Introduzione con [[{$p} Due]] e [[{$p} Mancante]].\n== Storia ==\nTesto storico con moka.\n== Uso ==\n"
            . "[https://example.org/live Esterno]\n{{{$p}Box|name=X}}\n[[Categoria:{$p}Figlia]]";
        $a = $this->good('create-page', ['title' => "{$p} Uno", 'text' => $text, 'reason' => 'live']);
        $this->assertSame('Success', $a['result']);
        $this->good('create-page', ['title' => "{$p} Due", 'text' => "Seconda pagina su moka [[{$p} Uno]]\n[[Categoria:{$p}Figlia]]", 'reason' => 'live']);
        $this->good('create-page', ['title' => "{$p} Uno/Sotto", 'text' => 'Sottopagina', 'reason' => 'live']);
        $this->good('create-page', ['title' => "{$p} Rinvio", 'text' => "#RINVIA [[{$p} Uno]]", 'reason' => 'live']);

        // Pages.
        $fetched = $this->good('fetch', ['id' => "{$p} Uno"]);
        $rev = $fetched['metadata']['revision'];
        $info = $this->good('get-page-info', ['title' => "{$p} Uno"]);
        $this->assertSame($rev, $info['revision']);
        $this->assertTrue($this->good('get-page-info', ['title' => "{$p} Rinvio"])['redirect']);
        $sections = $this->good('get-page-sections', ['title' => "{$p} Uno"]);
        $this->assertSame(['Storia', 'Uso'], array_column($sections['sections'], 'heading'));
        $this->assertStringContainsString('moka', $this->good('get-page-section', ['title' => "{$p} Uno", 'section' => 1])['text']);
        $preview = $this->good('preview-edit', ['title' => "{$p} Uno", 'text' => 'Nuovo testo']);
        $this->assertTrue($preview['changed']);
        $this->assertStringContainsString('Nuovo testo', $preview['diff']);
        $this->assertTrue($this->good('preview-edit', ['title' => "{$p} Uno", 'section' => 1, 'text' => "== Storia ==\nAltro"])['changed']);
        $this->assertStringContainsString('Ciao', $this->good('preview-edit', ['title' => "{$p} Nuovissima", 'text' => 'Ciao'])['diff']);
        $this->assertNotEmpty($this->good('get-random-page', ['count' => 2])['items']);
        $this->good('get-related-pages', ['title' => "{$p} Uno"]);
        $this->assertContains("{$p} Due", array_column($this->good('get-page-links', ['title' => "{$p} Uno"])['items'], 'title'));
        $this->assertSame('https://example.org/live', $this->good('get-external-links', ['title' => "{$p} Uno"])['items'][0]['url']);
        $this->assertContains("{$p} Due", array_column($this->good('get-backlinks', ['title' => "{$p} Uno"])['items'], 'title'));
        $this->assertContains("{$p} Rinvio", array_column($this->good('get-redirects', ['title' => "{$p} Uno"])['items'], 'title'));
        $this->assertContains("{$p} Uno/Sotto", array_column($this->good('get-subpages', ['title' => "{$p} Uno"])['items'], 'title'));
        $listed = $this->good('list-pages', ['prefix' => $p, 'limit' => 2]);
        $this->assertNotNull($listed['nextCursor']);
        $this->good('list-pages', ['prefix' => $p, 'limit' => 2, 'cursor' => $listed['nextCursor']]);

        // Search (index updates may lag on real wikis; only shapes are asserted).
        $this->good('search', ['query' => $p]);
        $this->good('advanced-search', ['query' => 'moka', 'what' => 'text']);
        $this->good('search-by-namespace', ['query' => 'moka', 'namespace' => 0]);
        $this->good('search-in-content', ['query' => 'moka', 'exactPhrase' => true]);
        $this->good('search-by-category', ['category' => "{$p}Figlia"]);
        $this->assertNotEmpty($this->good('search-by-author', ['user' => 'Admin', 'createdOnly' => true])['items']);
        $this->assertNotEmpty($this->good('search-by-date', ['from' => gmdate('Y-m-d', time() - 86400)])['items']);
        $this->assertNotEmpty($this->good('search-by-date', ['from' => gmdate('Y-m-d', time() - 86400), 'mode' => 'created'])['items']);

        // Categories.
        $this->assertContains("Categoria:{$p}Figlia", array_column($this->good('get-categories', ['title' => "{$p} Uno"])['categories'], 'title'));
        $this->good('list-categories', ['prefix' => $p]);
        $this->assertContains("{$p} Uno", array_column($this->good('get-category-members', ['category' => "Categoria:{$p}Figlia"])['items'], 'title'));
        $tree = $this->good('get-category-tree', ['category' => "{$p}Padre"]);
        $this->assertSame("Categoria:{$p}Figlia", $tree['tree']['subcategories'][0]['title']);
        $this->good('get-empty-categories', ['limit' => 50]);
        $this->good('get-uncategorized-pages');

        // History.
        $this->good('get-page-history', ['title' => "{$p} Uno"]);
        $this->good('get-recent-changes', ['limit' => 5]);
        $this->assertSame("{$p} Uno", $this->good('get-revision', ['revision' => $rev])['title']);
        $this->assertNotEmpty($this->good('get-user-contributions', ['user' => 'Admin', 'limit' => 3])['items']);
        $this->assertContains('Admin', array_column($this->good('get-page-contributors', ['title' => "{$p} Uno"])['items'], 'name'));

        // Writes on a single page.
        $this->good('update-page-section', ['title' => "{$p} Uno", 'revision' => $rev, 'section' => 1, 'text' => "== Storia ==\nStoria riscritta con moka.", 'reason' => 'live']);
        $rev2 = $this->good('get-page-info', ['title' => "{$p} Uno"])['revision'];
        $this->assertSame(1, $this->good('replace-text', ['title' => "{$p} Uno", 'revision' => $rev2, 'search' => 'riscritta', 'replace' => 'aggiornata', 'reason' => 'live'])['replacements']);
        $rev3 = $this->good('get-page-info', ['title' => "{$p} Uno"])['revision'];
        $this->assertFalse($this->good('add-category', ['title' => "{$p} Uno", 'revision' => $rev3, 'category' => "{$p}Padre", 'reason' => 'live'])['unchanged']);
        $rev4 = $this->good('get-page-info', ['title' => "{$p} Uno"])['revision'];
        $this->assertStringContainsString("[[Categoria:{$p}Padre]]", $this->good('fetch', ['id' => "{$p} Uno"])['text'], 'localised category prefix');
        $this->good('remove-category', ['title' => "{$p} Uno", 'revision' => $rev4, 'category' => "Category:{$p}Padre", 'reason' => 'live']);
        $this->bad('append-page', ['title' => "{$p} Uno", 'revision' => $rev, 'text' => 'stale', 'reason' => 'live']);
        $rev5 = $this->good('get-page-info', ['title' => "{$p} Uno"])['revision'];
        $this->good('update-page', ['title' => "{$p} Due", 'revision' => $this->good('get-page-info', ['title' => "{$p} Due"])['revision'], 'text' => "Seconda pagina riscritta [[{$p} Uno]]\n[[Categoria:{$p}Figlia]]", 'reason' => 'live']);
        $this->good('append-page', ['title' => "{$p} Uno", 'revision' => $rev5, 'text' => "\nCoda.", 'reason' => 'live']);

        // Compare and restore with a single-use ticket.
        $cmp = $this->good('compare-revisions', ['title' => "{$p} Uno", 'fromRevision' => $rev]);
        $this->assertNotSame('', $cmp['diff']);
        $this->assertArrayHasKey('restorePreview', $cmp);
        $restored = $this->good('restore-revision', $cmp['restorePreview'] + ['reason' => 'live', 'confirmed' => true]);
        $this->assertNotNull($restored['newRevision']);
        $this->assertSame($fetched['text'], $this->good('fetch', ['id' => "{$p} Uno"])['text']);

        // Move.
        $this->good('move-page', ['title' => "{$p} Due", 'revision' => $this->good('get-page-info', ['title' => "{$p} Due"])['revision'], 'destination' => "{$p} Tre", 'reason' => 'live']);
        $this->assertTrue($this->good('get-page-info', ['title' => "{$p} Due"])['redirect']);

        // Templates.
        $this->assertContains("Template:{$p}Box", array_column($this->good('list-templates', ['prefix' => $p])['items'], 'title'));
        $this->assertStringContainsString('{{{name}}}', $this->good('get-template', ['template' => "{$p}Box"])['text']);
        $this->assertContains("Template:{$p}Box", array_column($this->good('get-page-templates', ['title' => "{$p} Uno"])['items'], 'title'));
        $this->assertContains("{$p} Uno", array_column($this->good('get-template-usage', ['template' => "{$p}Box"])['items'], 'title'));
        $this->assertStringContainsString('<div>Z</div>', $this->good('expand-templates', ['text' => "{{{$p}Box|name=Z}}", 'title' => "{$p} Uno"])['text']);

        // Maintenance reports.
        foreach (
            ['get-orphan-pages', 'get-broken-links', 'get-short-pages', 'get-long-pages', 'get-double-redirects', 'get-broken-redirects',
            'get-dead-end-pages', 'get-unused-categories', 'get-wiki-statistics'] as $tool
        ) {
            $this->good($tool);
        }
        $this->assertContains("{$p} Mancante", array_column($this->good('get-broken-links', ['title' => "{$p} Uno"])['items'], 'title'));
        $this->assertSame([], $this->good('get-wiki-health', ['sampleSize' => 10])['unavailable']);

        // Files.
        $png = base64_encode("\x89PNG\r\n\x1a\n" . hex2bin('0000000d49484452000000010000000108060000001f15c4890000000d4944415478da63f8ffff3f0005fe02fea7d6a3a90000000049454e44ae426082'));
        $this->good('upload-file', ['filename' => "{$p}.png", 'base64' => $png, 'reason' => 'live']);
        $file = $this->good('get-file', ['filename' => "{$p}.png"]);
        $this->assertSame('image/png', $file['file']['mime']);
        $this->assertContains("{$p}.png", array_column($this->good('list-files', ['prefix' => $p])['items'], 'name'));
        $this->assertNotEmpty($this->good('get-file-history', ['filename' => "File:{$p}.png"])['items']);
        $this->good('get-unused-files');

        // Batch operations.
        $fetch = $this->good('batch-fetch', ['titles' => ["{$p} Uno", "{$p} Tre", "{$p} Assente"]]);
        $this->assertSame([true, true, false], array_column($fetch['items'], 'exists'));
        $edits = [['title' => "{$p} Uno", 'operation' => 'append', 'text' => "\nBatch."], ['title' => "{$p} Tre", 'operation' => 'replace-text', 'search' => 'riscritta', 'replace' => 'batch']];
        $bp = $this->good('batch-preview', ['edits' => $edits]);
        $this->assertSame(['changed', 'changed'], array_column($bp['items'], 'status'));
        $done = $this->good('batch-update', ['edits' => $edits, 'reason' => 'live', 'ticket' => $bp['ticket'], 'confirmed' => true]);
        $this->assertSame(['saved', 'saved'], array_column($done['items'], 'status'));
        $add = $this->good('batch-add-category', ['titles' => ["{$p} Uno", "{$p} Tre"], 'category' => "{$p}Vuota", 'reason' => 'live']);
        $this->good('batch-add-category', ['titles' => ["{$p} Uno", "{$p} Tre"], 'category' => "{$p}Vuota", 'reason' => 'live', 'ticket' => $add['ticket'], 'confirmed' => true]);
        $this->assertCount(2, $this->good('get-category-members', ['category' => "{$p}Vuota"])['items']);
        $rm = $this->good('batch-remove-category', ['titles' => ["{$p} Uno", "{$p} Tre"], 'category' => "{$p}Vuota", 'reason' => 'live']);
        $this->good('batch-remove-category', ['titles' => ["{$p} Uno", "{$p} Tre"], 'category' => "{$p}Vuota", 'reason' => 'live', 'ticket' => $rm['ticket'], 'confirmed' => true]);

        // Resources and prompts against the real wiki.
        $site = json_decode($this->rpc('resources/read', ['uri' => 'mediawiki://site/info'])['result']['contents'][0]['text'], true);
        $this->assertSame('Pagina principale', $site['mainPage']);
        $this->assertStringContainsString('Batch.', $this->rpc('resources/read', ['uri' => 'mediawiki://page/' . rawurlencode("{$p}_Uno")])['result']['contents'][0]['text']);

        // Two-step deletion with a single-use ticket.
        $prep = $this->good('prepare-delete', ['title' => "{$p} Uno/Sotto", 'reason' => 'live']);
        $confirm = ['title' => "{$p} Uno/Sotto", 'revision' => $prep['revision'], 'reason' => 'live', 'ticket' => $prep['ticket'], 'confirmed' => true];
        $this->good('delete-page', $confirm);
        $this->assertFalse($this->good('get-page-info', ['title' => "{$p} Uno/Sotto"])['exists']);
        $this->bad('delete-page', $confirm);
        $this->bad('prepare-delete', ['title' => 'Pagina principale', 'reason' => 'live']);
    }
}
