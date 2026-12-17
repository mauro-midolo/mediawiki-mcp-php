<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tests\Integration;

use MediaWikiMcp\Core\Application;
use MediaWikiMcp\Core\HttpRequest;
use MediaWikiMcp\Tests\Support\McpTestCase;

/**
 * Regression tests for the 22 tools and the transport behaviour of 1.0.0,
 * ported from the original tests/test.py scenarios.
 */
final class LegacyRegressionTest extends McpTestCase
{
    public const LEGACY_READ = ['search', 'fetch', 'check-permissions', 'get-categories', 'get-page-history', 'get-recent-changes',
        'list-pages', 'list-categories', 'get-category-members', 'get-backlinks', 'get-orphan-pages', 'get-broken-links', 'get-file',
        'compare-revisions'];
    public const LEGACY_WRITE = ['create-page', 'update-page', 'append-page', 'move-page', 'upload-file', 'prepare-delete', 'delete-page',
        'restore-revision'];

    public function testConfigurationAndTransportChecks(): void
    {
        $missing = (new Application(null))->handle(HttpRequest::create('POST', []));
        $this->assertSame(503, $missing->status);
        $this->assertSame(503, $this->post([], null, ['enabled' => false])->status);
        $this->assertSame(503, $this->post([], null, ['token_sha256' => 'short'])->status);
        $ping = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];
        $this->assertSame(403, $this->post($ping, null, [], [])->status, 'HTTPS required');
        $this->assertSame(200, $this->post($ping)->status);
        $this->assertSame(403, $this->post($ping, ['Authorization' => 'Bearer ' . self::TOKEN, 'X-Forwarded-Proto' => 'https'], [], [])->status);
        $this->assertSame(403, $this->post($ping, ['Authorization' => 'Bearer ' . self::TOKEN, 'Host' => 'other.example.org'])->status);
    }

    public function testManagedProxyKey(): void
    {
        $ping = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];
        $proxyCfg = ['trust_managed_proxy' => true, 'origin_host' => 'origin.example.org'];
        $this->assertSame(503, $this->post($ping, null, $proxyCfg, [])->status, 'missing proxy-key.php');
        $secret = str_repeat('c', 64);
        file_put_contents($this->dir . '/config/proxy-key.php', "<?php return '" . hash('sha256', $secret) . "';");
        $proxy = ['Host' => 'origin.example.org', 'X-Forwarded-Proto' => 'https', 'X-MCP-Proxy-Key' => $secret, 'Authorization' => 'Bearer ' . self::TOKEN];
        $this->assertSame(403, $this->post($ping, $proxy, [], [])->status, 'proxy key ignored in direct mode');
        $this->assertSame(200, $this->post($ping, $proxy, $proxyCfg, [])->status);
        foreach (
            [
            ['X-MCP-Proxy-Key' => str_repeat('a', 64)], ['X-MCP-Proxy-Key' => $secret . ', ' . $secret], ['Host' => 'other.example.org'],
            ['X-Forwarded-Proto' => 'http'], ['X-Forwarded-Proto' => 'https, http'], ['X-Forwarded-Proto' => ''],
            ] as $change
        ) {
            $this->assertSame(403, $this->post($ping, array_merge($proxy, $change), $proxyCfg, [])->status, json_encode($change) ?: '');
        }
        $noKey = $proxy;
        unset($noKey['X-MCP-Proxy-Key']);
        $this->assertSame(403, $this->post($ping, $noKey, $proxyCfg, [])->status);
        unset($proxy['Authorization']);
        $this->assertSame(401, $this->post($ping, $proxy, $proxyCfg, [])->status);
    }

    public function testAuthenticationOriginAndHandshake(): void
    {
        $ping = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];
        $this->assertSame(401, $this->post($ping, [])->status);
        $this->assertSame(401, $this->post($ping, ['Authorization' => 'Bearer ' . str_repeat('b', 64)])->status);
        $this->assertSame(403, $this->post($ping, ['Authorization' => 'Bearer ' . self::TOKEN, 'Origin' => 'https://example.net'])->status);
        $init = $this->rpc('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 't', 'version' => '1']]);
        $this->assertSame('2025-06-18', $init['result']['protocolVersion']);
        $this->assertSame(202, $this->post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])->status);
        $this->assertSame(405, $this->post('', null, [], ['HTTPS' => 'on'], 'GET')->status);
        $this->assertSame(415, $this->post($ping, ['Authorization' => 'Bearer ' . self::TOKEN, 'Content-Type' => 'text/plain'])->status);
    }

    public function testDefaultAndOptInToolLists(): void
    {
        $default = $this->toolNames();
        foreach (self::LEGACY_READ as $t) {
            $this->assertContains($t, $default);
        }
        foreach (self::LEGACY_WRITE as $t) {
            $this->assertNotContains($t, $default);
        }
        $all = $this->toolNames($this->allowAll());
        foreach ([...self::LEGACY_READ, ...self::LEGACY_WRITE] as $t) {
            $this->assertContains($t, $all);
        }
        $this->assertCount(22, array_intersect($all, [...self::LEGACY_READ, ...self::LEGACY_WRITE]));
        $restoreOnly = $this->toolNames(['allow_restore' => true]);
        $this->assertNotContains('restore-revision', $restoreOnly, 'restore needs allow_write too');
    }

    public function testReadTools(): void
    {
        $this->wiki->createPage('Lunga', str_repeat('è', 12000) . 'Fine');
        $this->assertSame('Caffè', $this->good('search', ['query' => 'Caffè'])['results'][0]['title']);
        $this->assertSame([], $this->good('search', ['query' => 'zero-results-here'])['results']);
        $this->assertSame('Fine', $this->good('fetch', ['id' => 'Lunga', 'part' => 2])['text']);
        $this->assertSame(2, $this->good('fetch', ['id' => 'Lunga'])['metadata']['parts']);
        $this->bad('fetch', ['id' => 'Privata']);
        $this->bad('fetch', ['id' => 'A|B']);
        $this->assertSame(-32602, $this->call('edit', ['id' => 'A'])['error']['code']);
        $this->good('get-page-history', ['title' => 'Caffè']);
        $this->assertNotEmpty($this->good('get-categories', ['title' => 'Caffè'])['categories']);
        $this->assertNotEmpty($this->good('get-recent-changes')['changes']);
        $this->bad('delete-page');
        $this->assertNotContains('delete-page', $this->good('check-permissions')['enabledTools']);
        $this->assertTrue($this->good('check-permissions', [], $this->allowAll())['deleteRight']);
    }

    public function testCursorsAndCatalog(): void
    {
        $first = $this->good('list-pages', ['limit' => 1]);
        $this->assertNotNull($first['nextCursor']);
        $second = $this->good('list-pages', ['limit' => 1, 'cursor' => $first['nextCursor']]);
        $this->assertNotSame($first['items'], $second['items']);
        $this->bad('list-pages', ['limit' => 1, 'cursor' => $first['nextCursor'] . 'X']);
        $this->bad('list-pages', ['limit' => 1, 'cursor' => $first['nextCursor'], 'prefix' => 'A']);
        $this->bad('list-pages', ['limit' => 51]);
        $this->bad('list-pages', ['namespace' => -1]);
        $this->good('list-categories');
        $members = $this->good('get-category-members', ['category' => 'Categoria:Bevande']);
        $this->assertContains('Caffè', array_column($members['items'], 'title'));
        $this->bad('get-category-members', ['category' => 'A|B']);
        $this->assertContains('Home', array_column($this->good('get-backlinks', ['title' => 'Caffè'])['items'], 'title'));
        $this->assertSame('Lonelypages', $this->good('get-orphan-pages')['report']);
        $this->assertSame('Wantedpages', $this->good('get-broken-links')['report']);
        $broken = $this->good('get-broken-links', ['title' => 'Caffè']);
        $this->assertSame([['title' => 'Assente', 'ns' => 0]], $broken['items']);
    }

    public function testFiles(): void
    {
        $file = $this->good('get-file', ['filename' => 'Logo.png']);
        $this->assertSame('image/png', $file['file']['mime']);
        $data = $this->good('get-file', ['filename' => 'File:Logo.png', 'dataPart' => 1])['data'];
        $this->assertSame($this->wiki->files['Logo.png']['bytes'], base64_decode($data['base64']));
        $this->bad('get-file', ['filename' => 'External.pdf', 'dataPart' => 1]);
        $this->assertNotEmpty($this->good('get-file', ['filename' => 'Immagine:Logo.png'])['title']);
    }

    public function testCompareAndRestore(): void
    {
        $c = $this->allowAll();
        $revs = $this->wiki->pages['Caffè']['revs'];
        $preview = $this->good('compare-revisions', ['title' => 'Caffè', 'fromRevision' => $revs[0]], $c);
        $this->assertStringContainsString('+ Aggiunta.', $preview['diff']);
        $this->assertArrayHasKey('restorePreview', $preview);
        $this->assertArrayNotHasKey('restorePreview', $this->good('compare-revisions', ['title' => 'Caffè', 'fromRevision' => $revs[0]]), 'restore disabled');
        $this->wiki->editPage('Home', fn ($t) => $t . ' more');
        $this->assertArrayNotHasKey('restorePreview', $this->good('compare-revisions', ['title' => 'Home', 'fromRevision' => $this->wiki->pages['Home']['revs'][0]], $c));
        $this->wiki->editPage('Protetta', fn ($t) => $t . ' more');
        $this->assertArrayNotHasKey('restorePreview', $this->good('compare-revisions', ['title' => 'Protetta', 'fromRevision' => $this->wiki->pages['Protetta']['revs'][0]], $c));

        $restore = $preview['restorePreview'] + ['reason' => 'test', 'confirmed' => true];
        foreach ([['confirmed' => false], ['targetRevision' => 3], ['ticket' => '1234567890.' . str_repeat('a', 64)], ['title' => 'Diverso']] as $change) {
            $this->bad('restore-revision', array_merge($restore, $change), $c);
        }
        $out = $this->good('restore-revision', $restore, $c);
        $this->assertSame($revs[0], $out['targetRevision']);
        $this->assertSame($this->wiki->revisions[$revs[0]]['text'], $this->wiki->text('Caffè'));
        $this->bad('restore-revision', $restore, $c); // The page has a new revision, so the ticket no longer matches.
    }

    public function testRestoreRejectsChangedPage(): void
    {
        $c = $this->allowAll();
        $revs = $this->wiki->pages['Caffè']['revs'];
        $preview = $this->good('compare-revisions', ['title' => 'Caffè', 'fromRevision' => $revs[0]], $c);
        $this->wiki->editPage('Caffè', fn ($t) => $t . ' concurrent');
        $this->bad('restore-revision', $preview['restorePreview'] + ['reason' => 'test', 'confirmed' => true], $c);
    }

    public function testWriteTools(): void
    {
        $c = $this->allowAll();
        $rev = $this->wiki->lastRev('Caffè');
        $arg = ['title' => 'Caffè', 'revision' => $rev, 'reason' => 'test'];
        $created = $this->good('create-page', ['title' => 'Nuova', 'reason' => 'test', 'text' => 'Test'], $c);
        $this->assertSame('Success', $created['result']);
        $this->assertSame('[Wiki MCP] test', $this->wiki->revisions[$this->wiki->lastRev('Nuova')]['comment']);
        $this->bad('create-page', ['title' => 'Caffè', 'reason' => 'test', 'text' => 'Test'], $c);
        $this->bad('create-page', ['title' => 'Template:Nuovo', 'reason' => 'test', 'text' => 'Test'], $c);
        $this->good('update-page', $arg + ['text' => 'Nuovo'], $c);
        $this->bad('append-page', $arg + ['text' => 'Altro'], $c, 'stale revision');
        $this->good('append-page', ['revision' => $this->wiki->lastRev('Caffè')] + $arg + ['text' => ' Altro'], $c);
        $this->assertSame('Nuovo Altro', $this->wiki->text('Caffè'));
        $this->bad('move-page', ['revision' => $this->wiki->lastRev('Caffè')] + $arg + ['destination' => 'Home'], $c);
        $this->good('move-page', ['revision' => $this->wiki->lastRev('Caffè')] + $arg + ['destination' => 'Caffè nuovo'], $c);
        $this->assertArrayHasKey('Caffè nuovo', $this->wiki->pages);
        $this->good('upload-file', ['filename' => 'Verifica.pdf', 'base64' => base64_encode('%PDF-1.5'), 'reason' => 'test'], $c);
        $this->bad('upload-file', ['filename' => 'Verifica.php', 'base64' => base64_encode('%PDF-1.5'), 'reason' => 'test'], $c);
        $this->bad('upload-file', ['filename' => 'Falso.png', 'base64' => base64_encode('%PDF-1.5'), 'reason' => 'test'], $c);
        $this->bad('upload-file', ['filename' => 'Verifica.pdf', 'base64' => base64_encode('%PDF-1.5'), 'reason' => 'again'], $c);
    }

    public function testDeleteConfirmation(): void
    {
        $c = $this->allowAll();
        $this->wiki->createPage('Nuova', 'x');
        foreach (['Home', 'Protetta', 'File:Logo.png', 'Inesistente', 'A|B'] as $title) {
            $this->bad('prepare-delete', ['title' => $title, 'reason' => 'test'], $c);
        }
        $this->wiki->rights = ['read', 'edit'];
        $this->assertFalse($this->good('check-permissions', [], $c)['deleteRight']);
        $this->bad('prepare-delete', ['title' => 'Caffè', 'reason' => 'test'], $c);
        $this->wiki->rights = ['read', 'edit', 'delete'];

        $preview = $this->good('prepare-delete', ['title' => 'Caffè', 'reason' => 'test'], $c);
        $this->assertSame(75, strlen($preview['ticket']));
        $confirm = ['title' => 'Caffè', 'revision' => $preview['revision'], 'reason' => 'test', 'ticket' => $preview['ticket'], 'confirmed' => true];
        foreach ([['reason' => 'altro'], ['title' => 'Tè'], ['confirmed' => false], ['ticket' => '1000000000.' . str_repeat('a', 64)]] as $change) {
            $this->bad('delete-page', array_merge($confirm, $change), $c);
        }
        $noConfirm = $confirm;
        unset($noConfirm['confirmed']);
        $this->bad('delete-page', $noConfirm, $c);

        $this->now += 301;
        $this->bad('delete-page', $confirm, $c, 'expired');
        $this->now -= 301;

        $this->wiki->editPage('Caffè', fn ($t) => $t . ' x');
        $this->bad('delete-page', $confirm, $c, 'revision changed');
        $this->assertSame([], array_filter($this->wiki->log, static fn ($l) => $l['action'] === 'delete'));

        $preview = $this->good('prepare-delete', ['title' => 'Caffè', 'reason' => 'test'], $c);
        $confirm = ['revision' => $preview['revision'], 'ticket' => $preview['ticket']] + $confirm;
        $this->assertSame(77, $this->good('delete-page', $confirm, $c)['logid']);
        $this->assertArrayNotHasKey('Caffè', $this->wiki->pages);
    }

    public function testDeleteTicketIsSingleUse(): void
    {
        $c = $this->allowAll();
        $preview = $this->good('prepare-delete', ['title' => 'Tè', 'reason' => 'test'], $c);
        $confirm = ['title' => 'Tè', 'revision' => $preview['revision'], 'reason' => 'test', 'ticket' => $preview['ticket'], 'confirmed' => true];
        $this->good('delete-page', $confirm, $c);
        $this->wiki->createPage('Tè', 'recreated');
        $this->wiki->pages['Tè']['revs'] = [$preview['revision']];
        $this->wiki->pages['Tè']['pageid'] = $preview['pageid'];
        $this->assertStringContainsString('already used', $this->bad('delete-page', $confirm, $c));
    }

    public function testWrongBotPassword(): void
    {
        $out = $this->call('fetch', ['id' => 'Caffè'], ['bot_password' => 'wrong']);
        $this->assertStringContainsString('rejected', $out['result']['content'][0]['text']);
    }
}
