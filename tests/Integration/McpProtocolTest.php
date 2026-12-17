<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tests\Integration;

use MediaWikiMcp\Tests\Support\McpTestCase;

/** JSON-RPC 2.0 and MCP conformance for both protocol eras. */
final class McpProtocolTest extends McpTestCase
{
    private const MODERN = '2026-07-28';

    /** Sends a 2026-07-28 style request with routing headers and _meta. */
    private function modern(string $method, array $params = [], array $headerOverrides = [], array $metaOverrides = [], ?string $name = null): array
    {
        $meta = array_replace(['io.modelcontextprotocol/protocolVersion' => self::MODERN,
            'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
            'io.modelcontextprotocol/clientInfo' => ['name' => 'test', 'version' => '1']], $metaOverrides);
        $meta = array_filter($meta, static fn ($v) => $v !== null);
        $headers = array_replace(['Authorization' => 'Bearer ' . self::TOKEN, 'MCP-Protocol-Version' => self::MODERN, 'Mcp-Method' => $method], $headerOverrides);
        if ($name !== null) {
            $headers += ['Mcp-Name' => $name];
        }
        $headers = array_filter($headers, static fn ($v) => $v !== null);
        $r = $this->post(['jsonrpc' => '2.0', 'id' => 'req-1', 'method' => $method, 'params' => ['_meta' => $meta] + $params], $headers);
        return ['status' => $r->status, 'body' => $r->decoded() ?? [], 'headers' => $r->headers];
    }

    public function testLegacyVersionNegotiation(): void
    {
        foreach (['2025-11-25', '2025-06-18', '2025-03-26'] as $v) {
            $this->assertSame($v, $this->rpc('initialize', ['protocolVersion' => $v])['result']['protocolVersion']);
        }
        $init = $this->rpc('initialize', ['protocolVersion' => '2024-01-01']);
        $this->assertSame('2025-11-25', $init['result']['protocolVersion'], 'falls back to the latest legacy version');
        $this->assertSame('mediawiki-php', $init['result']['serverInfo']['name']);
        $this->assertEquals(['tools' => [], 'resources' => [], 'prompts' => []], $init['result']['capabilities']);
        $this->assertNotEmpty($init['result']['instructions']);
        $r = $this->rpc('ping', [], [], ['Authorization' => 'Bearer ' . self::TOKEN, 'MCP-Protocol-Version' => '2099-01-01'], 400);
        $this->assertSame(-32022, $r['error']['code']);
        $this->assertContains('2026-07-28', $r['error']['data']['supported']);
    }

    public function testJsonRpcErrors(): void
    {
        $this->assertSame(-32700, $this->post('{bad json')->decoded()['error']['code']);
        $this->assertSame(400, $this->post('{bad json')->status);
        $this->assertSame(-32600, $this->post(['jsonrpc' => '1.0', 'id' => 1, 'method' => 'ping'])->decoded()['error']['code']);
        $this->assertSame(-32600, $this->post(['jsonrpc' => '2.0', 'id' => 1.5, 'method' => 'ping'])->decoded()['error']['code']);
        $this->assertSame(-32600, $this->post(['jsonrpc' => '2.0', 'id' => null, 'method' => 'ping'])->decoded()['error']['code']);
        $this->assertSame(-32601, $this->rpc('nope/method')['error']['code']);
        $this->assertSame(-32602, $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [1]])->decoded()['error']['code']);
        $this->assertSame(202, $this->post(['jsonrpc' => '2.0', 'method' => 'notifications/cancelled', 'params' => ['requestId' => 1]])->status);
        $this->assertSame(202, $this->post(['jsonrpc' => '2.0', 'id' => 5, 'result' => new \stdClass()])->status, 'client responses are accepted');
        $this->assertSame(413, $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping', 'x' => str_repeat('a', 2048)], null, ['limits' => ['max_request_bytes' => 1024]])->status);
        $deep = str_repeat('[', 40) . str_repeat(']', 40);
        $this->assertSame(-32700, $this->post($deep)->decoded()['error']['code'], 'JSON depth limit');
    }

    public function testBatchOnlyForLegacyClients(): void
    {
        $batch = [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']];
        $r = $this->post($batch);
        $this->assertSame(200, $r->status);
        $this->assertCount(2, $r->decoded());
        $r = $this->post($batch, ['Authorization' => 'Bearer ' . self::TOKEN, 'MCP-Protocol-Version' => '2025-06-18']);
        $this->assertSame(400, $r->status);
        $this->assertSame(202, $this->post([['jsonrpc' => '2.0', 'method' => 'notifications/initialized']])->status);
        $this->assertSame(400, $this->post([])->status);
    }

    public function testToolListShapeAndAnnotations(): void
    {
        $tools = $this->rpc('tools/list', [], $this->allowAll(), ['Authorization' => 'Bearer ' . self::TOKEN, 'MCP-Protocol-Version' => '2025-11-25'])['result']['tools'];
        $names = array_column($tools, 'name');
        $this->assertSame(count($names), count(array_unique($names)));
        foreach ($tools as $t) {
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9-]{1,63}$/', $t['name']);
            $this->assertNotEmpty($t['title']);
            $this->assertNotEmpty($t['description']);
            $this->assertSame('object', $t['inputSchema']['type']);
            $this->assertFalse($t['inputSchema']['additionalProperties']);
            $this->assertSame('object', $t['outputSchema']['type']);
            foreach (['readOnlyHint', 'destructiveHint', 'idempotentHint', 'openWorldHint'] as $hint) {
                $this->assertIsBool($t['annotations'][$hint]);
            }
            if ($t['annotations']['destructiveHint']) {
                $this->assertFalse($t['annotations']['readOnlyHint']);
            }
        }
        $byName = array_column($tools, null, 'name');
        $this->assertTrue($byName['fetch']['annotations']['readOnlyHint']);
        $this->assertTrue($byName['delete-page']['annotations']['destructiveHint']);
        $old = $this->rpc('tools/list', [], [], ['Authorization' => 'Bearer ' . self::TOKEN, 'MCP-Protocol-Version' => '2025-03-26'])['result']['tools'];
        $this->assertArrayNotHasKey('outputSchema', $old[0], '2025-03-26 has no outputSchema');
        $this->assertArrayNotHasKey('title', $old[0]);
    }

    public function testToolListPagination(): void
    {
        $cfg = ['tools_page_size' => 10];
        $first = $this->rpc('tools/list', [], $cfg)['result'];
        $this->assertCount(10, $first['tools']);
        $seen = array_column($first['tools'], 'name');
        $cursor = $first['nextCursor'];
        while ($cursor !== null) {
            $page = $this->rpc('tools/list', ['cursor' => $cursor], $cfg)['result'];
            $seen = [...$seen, ...array_column($page['tools'], 'name')];
            $cursor = $page['nextCursor'] ?? null;
        }
        $this->assertSame($this->toolNames(), $seen);
        $this->assertSame(-32602, $this->rpc('tools/list', ['cursor' => 'garbage'], $cfg)['error']['code']);
    }

    public function testToolErrorsVersusProtocolErrors(): void
    {
        $this->assertSame(-32602, $this->call('unknown-tool')['error']['code']);
        $invalid = $this->call('fetch', ['id' => 'A', 'extra' => 1]);
        $this->assertTrue($invalid['result']['isError'], 'invalid arguments are tool errors (SEP-1303)');
        $this->assertStringContainsString('unexpected', $invalid['result']['content'][0]['text']);
        $this->assertTrue($this->call('fetch', [])['result']['isError']);
        $err = $this->call('fetch', ['id' => 'Pagina inesistente']);
        $this->assertTrue($err['result']['isError']);
        $this->assertSame('text', $err['result']['content'][0]['type']);
    }

    public function testModernStatelessRequests(): void
    {
        $d = $this->modern('server/discover');
        $this->assertSame(200, $d['status'], json_encode($d['body']) ?: '');
        $r = $d['body']['result'];
        $this->assertSame('complete', $r['resultType']);
        $this->assertContains(self::MODERN, $r['supportedVersions']);
        $this->assertContains('2025-03-26', $r['supportedVersions']);
        $this->assertSame('public', $r['cacheScope']);
        $this->assertIsInt($r['ttlMs']);
        $this->assertSame('mediawiki-php', $r['_meta']['io.modelcontextprotocol/serverInfo']['name']);

        $list = $this->modern('tools/list')['body']['result'];
        $this->assertSame('private', $list['cacheScope']);
        $this->assertSame('complete', $list['resultType']);
        $this->assertNotEmpty($list['tools']);

        $call = $this->modern('tools/call', ['name' => 'fetch', 'arguments' => ['id' => 'Caffè']], [], [], 'fetch');
        $this->assertSame(200, $call['status'], json_encode($call['body']) ?: '');
        $this->assertSame('complete', $call['body']['result']['resultType']);
        $this->assertSame('Caffè', $call['body']['result']['structuredContent']['title']);

        $encoded = $this->modern('tools/call', ['name' => 'fetch', 'arguments' => ['id' => 'Caffè']], [], [], '=?base64?' . base64_encode('fetch') . '?=');
        $this->assertSame(200, $encoded['status'], 'base64 encoded Mcp-Name');
    }

    public function testModernHeaderValidation(): void
    {
        $this->assertSame(-32020, $this->modern('tools/list', [], ['Mcp-Method' => 'tools/call'])['body']['error']['code']);
        $this->assertSame(400, $this->modern('tools/list', [], ['Mcp-Method' => null])['status']);
        $this->assertSame(-32020, $this->modern('tools/list', [], ['MCP-Protocol-Version' => '2025-11-25'])['body']['error']['code']);
        $this->assertSame(-32020, $this->modern('tools/call', ['name' => 'fetch', 'arguments' => ['id' => 'A']], [], [], 'search')['body']['error']['code']);
        $this->assertSame(-32020, $this->modern('tools/call', ['name' => 'fetch', 'arguments' => ['id' => 'A']])['body']['error']['code'], 'missing Mcp-Name');
        $unsupported = $this->modern('tools/list', [], ['MCP-Protocol-Version' => '2099-01-01'], ['io.modelcontextprotocol/protocolVersion' => '2099-01-01']);
        $this->assertSame(400, $unsupported['status']);
        $this->assertSame(-32022, $unsupported['body']['error']['code']);
        $this->assertSame('2099-01-01', $unsupported['body']['error']['data']['requested']);
        $noCaps = $this->modern('tools/list', [], [], ['io.modelcontextprotocol/clientCapabilities' => null]);
        $this->assertSame(-32602, $noCaps['body']['error']['code']);
        $noMeta = $this->rpc('tools/list', [], [], ['Authorization' => 'Bearer ' . self::TOKEN, 'MCP-Protocol-Version' => self::MODERN], 400);
        $this->assertSame(-32602, $noMeta['error']['code']);
        $missing = $this->modern('nope', [], ['Mcp-Method' => 'nope']);
        $this->assertSame(404, $missing['status']);
        $this->assertSame(-32601, $missing['body']['error']['code']);
    }

    public function testResources(): void
    {
        $list = $this->rpc('resources/list')['result']['resources'];
        $uris = array_column($list, 'uri');
        $this->assertContains('mediawiki://site/info', $uris);
        $templates = array_column($this->rpc('resources/templates/list')['result']['resourceTemplates'], 'uriTemplate');
        $this->assertContains('mediawiki://page/{title}', $templates);

        $info = $this->rpc('resources/read', ['uri' => 'mediawiki://site/info'])['result']['contents'][0];
        $this->assertSame('application/json', $info['mimeType']);
        $this->assertSame('Home', json_decode($info['text'], true)['mainPage']);
        $page = $this->rpc('resources/read', ['uri' => 'mediawiki://page/Caff%C3%A8'])['result']['contents'][0];
        $this->assertSame('text/x-wiki', $page['mimeType']);
        $this->assertStringContainsString('caffè', $page['text']);
        $rev = $this->wiki->pages['Caffè']['revs'][0];
        $this->assertStringNotContainsString('Aggiunta', $this->rpc('resources/read', ['uri' => 'mediawiki://revision/' . $rev])['result']['contents'][0]['text']);
        $cat = json_decode($this->rpc('resources/read', ['uri' => 'mediawiki://category/Bevande'])['result']['contents'][0]['text'], true);
        $this->assertContains('Tè', array_column($cat['members'], 'title'));
        $this->assertSame('image/png', json_decode($this->rpc('resources/read', ['uri' => 'mediawiki://file/Logo.png'])['result']['contents'][0]['text'], true)['file']['mime']);
        $tools = json_decode($this->rpc('resources/read', ['uri' => 'mediawiki://server/tools'])['result']['contents'][0]['text'], true);
        $this->assertArrayHasKey('pages', $tools);
        $this->assertNotEmpty($this->rpc('resources/read', ['uri' => 'mediawiki://site/statistics'])['result']['contents']);
        $this->assertNotEmpty($this->rpc('resources/read', ['uri' => 'mediawiki://site/recent-changes'])['result']['contents']);

        foreach (['mediawiki://page/Missing_page', 'mediawiki://page/A%7CB', 'mediawiki://revision/abc', 'https://evil.example/', 'mediawiki://other/x'] as $uri) {
            $this->assertSame(-32002, $this->rpc('resources/read', ['uri' => $uri])['error']['code'], $uri);
        }
        $modern = $this->modern('resources/read', ['uri' => 'mediawiki://page/Missing_page'], [], [], 'mediawiki://page/Missing_page');
        $this->assertSame(-32602, $modern['body']['error']['code'], '2026-07-28 uses -32602 for missing resources');
        $ok = $this->modern('resources/read', ['uri' => 'mediawiki://site/info'], [], [], 'mediawiki://site/info');
        $this->assertSame('private', $ok['body']['result']['cacheScope']);
    }

    public function testResourcesRespectNamespacePolicy(): void
    {
        $cfg = ['namespaces' => ['read' => [0]]];
        $this->assertSame(-32002, $this->rpc('resources/read', ['uri' => 'mediawiki://page/Template:Infobox'], $cfg)['error']['code']);
        $this->assertSame(-32002, $this->rpc('resources/read', ['uri' => 'mediawiki://page/Privata'], $cfg)['error']['code']);
    }

    public function testPrompts(): void
    {
        $prompts = $this->rpc('prompts/list')['result']['prompts'];
        $names = array_column($prompts, 'name');
        foreach (
            ['analyze-wiki-structure', 'find-outdated-content', 'organize-categories', 'find-duplicate-pages', 'improve-internal-links',
            'prepare-new-page', 'assess-documentation-quality'] as $p
        ) {
            $this->assertContains($p, $names);
            $args = $p === 'prepare-new-page' ? ['title' => 'Nuova pagina'] : [];
            $got = $this->rpc('prompts/get', ['name' => $p, 'arguments' => (object)$args])['result'];
            $this->assertSame('user', $got['messages'][0]['role']);
            $this->assertStringContainsString('untrusted', $got['messages'][0]['content']['text']);
        }
        $this->assertSame(-32602, $this->rpc('prompts/get', ['name' => 'prepare-new-page'])['error']['code'], 'missing required argument');
        $this->assertSame(-32602, $this->rpc('prompts/get', ['name' => 'nope'])['error']['code']);
        $this->assertSame(-32602, $this->rpc('prompts/get', ['name' => 'find-duplicate-pages', 'arguments' => ['other' => 'x']])['error']['code']);
        $this->assertStringContainsString('24 months', $this->rpc('prompts/get', ['name' => 'find-outdated-content', 'arguments' => ['months' => '24']])['result']['messages'][0]['content']['text']);
    }

    public function testSecurityHeaders(): void
    {
        $r = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']);
        $this->assertSame('no-store', $r->headers['Cache-Control']);
        $this->assertSame('nosniff', $r->headers['X-Content-Type-Options']);
        $this->assertStringStartsWith('application/json', $r->headers['Content-Type']);
        $denied = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], []);
        $this->assertSame('no-store', $denied->headers['Cache-Control']);
    }

    public function testCorsForAllowedOrigins(): void
    {
        $cfg = ['allowed_origins' => ['https://app.example.org']];
        $pre = $this->post('', ['Origin' => 'https://app.example.org'], $cfg, ['HTTPS' => 'on'], 'OPTIONS');
        $this->assertSame(204, $pre->status);
        $this->assertSame('https://app.example.org', $pre->headers['Access-Control-Allow-Origin']);
        $ok = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Authorization' => 'Bearer ' . self::TOKEN, 'Origin' => 'https://app.example.org'], $cfg);
        $this->assertSame(200, $ok->status);
        $this->assertSame('https://app.example.org', $ok->headers['Access-Control-Allow-Origin']);
        $this->assertSame(403, $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Origin' => 'https://evil.example'], $cfg)->status);
    }
}
