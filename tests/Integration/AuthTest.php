<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tests\Integration;

use MediaWikiMcp\Tests\Support\McpTestCase;

/** Authentication modes, profiles, permission intersection and rate limits. */
final class AuthTest extends McpTestCase
{
    private const READER = 'rrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrrr';
    private const EDITOR = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
    private const LIMITED = 'llllllllllllllllllllllllllllllllllllllll';

    private function multi(): array
    {
        return $this->allowAll() + ['token_sha256' => '', 'tokens' => [
            ['name' => 'reader', 'sha256' => hash('sha256', self::READER), 'profile' => 'read-only'],
            ['name' => 'editor', 'sha256' => hash('sha256', self::EDITOR), 'profile' => 'editor'],
            ['name' => 'limited', 'sha256' => hash('sha256', self::LIMITED), 'profile' => 'administrator', 'tools' => ['fetch', 'check-permissions']],
        ]];
    }

    private function as(string $token, string $method, array $params = []): array
    {
        $r = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object)$params], ['Authorization' => 'Bearer ' . $token], $this->multi());
        return $r->decoded() ?? ['status' => $r->status];
    }

    public function testProfilesSelectTools(): void
    {
        $reader = array_column($this->as(self::READER, 'tools/list')['result']['tools'], 'name');
        $editor = array_column($this->as(self::EDITOR, 'tools/list')['result']['tools'], 'name');
        $limited = array_column($this->as(self::LIMITED, 'tools/list')['result']['tools'], 'name');
        $this->assertContains('fetch', $reader);
        $this->assertNotContains('update-page', $reader);
        $this->assertContains('update-page', $editor);
        $this->assertContains('move-page', $editor);
        $this->assertNotContains('delete-page', $editor);
        $this->assertNotContains('restore-revision', $editor);
        $this->assertSame(['fetch', 'check-permissions'], $limited);
        $this->assertSame(-32602, $this->as(self::READER, 'tools/call', ['name' => 'update-page', 'arguments' => new \stdClass()])['error']['code']);
        $this->assertSame(-32602, $this->as(self::LIMITED, 'tools/call', ['name' => 'search', 'arguments' => ['query' => 'x']])['error']['code']);
        $perm = $this->as(self::EDITOR, 'tools/call', ['name' => 'check-permissions'])['result']['structuredContent'];
        $this->assertSame('editor', $perm['principal']['profile']);
        $this->assertSame(['read', 'edit', 'move', 'upload'], $perm['effectivePermissions']);
    }

    public function testServerSwitchesCapProfiles(): void
    {
        $cfg = $this->multi();
        $cfg['allow_write'] = false;
        $r = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => 'Bearer ' . self::EDITOR], $cfg);
        $names = array_column($r->decoded()['result']['tools'], 'name');
        $this->assertNotContains('update-page', $names);
        $this->assertContains('upload-file', $names, 'allow_upload still on');
    }

    public function testWikiRightsIntersection(): void
    {
        $this->wiki->rights = ['read'];
        $r = $this->as(self::EDITOR, 'tools/call', ['name' => 'append-page', 'arguments' => ['title' => 'Tè', 'revision' => $this->wiki->lastRev('Tè'), 'text' => 'x', 'reason' => 'r']]);
        $this->assertTrue($r['result']['isError']);
        $this->assertStringContainsString('"edit" right', $r['result']['content'][0]['text']);
        $perm = $this->as(self::EDITOR, 'tools/call', ['name' => 'check-permissions'])['result']['structuredContent'];
        $this->assertSame(['read'], $perm['effectivePermissions']);
        $this->wiki->rights = ['read', 'edit'];
        $r = $this->as(self::EDITOR, 'tools/call', ['name' => 'create-page', 'arguments' => ['title' => 'Nuova', 'text' => 'x', 'reason' => 'r']]);
        $this->assertStringContainsString('createpage', $r['result']['content'][0]['text']);
    }

    public function testAuthFailureRateLimit(): void
    {
        $cfg = ['rate_limit' => ['auth_failures_per_minute' => 3]];
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(401, $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Authorization' => 'Bearer ' . str_repeat('x', 40)], $cfg)->status);
        }
        $blocked = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], null, $cfg);
        $this->assertSame(429, $blocked->status, 'even a valid token waits after repeated failures from the same IP');
        $this->now += 60;
        $this->assertSame(200, $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], null, $cfg)->status);
    }

    public function testRequestAndWriteRateLimits(): void
    {
        $cfg = ['rate_limit' => ['requests_per_minute' => 2]];
        $this->assertSame(200, $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], null, $cfg)->status);
        $this->assertSame(200, $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], null, $cfg)->status);
        $r = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], null, $cfg);
        $this->assertSame(429, $r->status);
        $this->assertArrayHasKey('Retry-After', $r->headers);

        $this->now += 120;
        $cfg = $this->allowAll() + ['rate_limit' => ['writes_per_minute' => 1]];
        $this->good('append-page', ['title' => 'Tè', 'revision' => $this->wiki->lastRev('Tè'), 'text' => 'x', 'reason' => 'r'], $cfg);
        $msg = $this->bad('append-page', ['title' => 'Tè', 'revision' => $this->wiki->lastRev('Tè'), 'text' => 'y', 'reason' => 'r'], $cfg);
        $this->assertStringContainsString('rate limit', $msg);
        $this->assertSame(200, $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], null, $cfg)->status, 'reads still work');
    }

    public function testAnonymousPublicWiki(): void
    {
        $cfg = ['mode' => 'none', 'bot_user' => '', 'bot_password' => '', 'token_sha256' => '', 'allow_write' => true];
        $r = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [], $cfg);
        $this->assertSame(200, $r->status);
        $names = array_column($r->decoded()['result']['tools'], 'name');
        $this->assertNotContains('update-page', $names, 'anonymous access is read-only');
        $this->wiki->loggedIn = false;
        $out = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'fetch', 'arguments' => ['id' => 'Tè']]], [], $cfg)->decoded();
        $this->assertSame('Tè', $out['result']['structuredContent']['title']);
        $this->assertSame(0, $this->wiki->logins);
        foreach ($this->wiki->requests as $req) {
            $this->assertArrayNotHasKey('assert', $req, 'anonymous requests do not assert a user');
        }
    }

    public function testWikiOAuthAccessToken(): void
    {
        $this->wiki->requireBearer = 'owner-only-token';
        $cfg = ['bot_user' => '', 'bot_password' => '', 'wiki_oauth_token' => 'owner-only-token'];
        $this->assertSame('Tè', $this->good('fetch', ['id' => 'Tè'], $cfg)['title']);
        $this->assertSame(0, $this->wiki->logins);
        $this->assertTrue($this->call('fetch', ['id' => 'Tè'], ['wiki_oauth_token' => 'wrong'] + $cfg)['result']['isError']);
    }

    public function testOAuthResourceServer(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false) {
            $this->markTestSkipped('OpenSSL cannot generate keys (set OPENSSL_CONF).');
        }
        file_put_contents($this->dir . '/config/issuer.pem', openssl_pkey_get_details($key)['key']);
        $enc = static fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $jwt = function (string $scope) use ($key, $enc): string {
            $claims = ['iss' => 'https://issuer.example/', 'sub' => 'owner', 'aud' => self::ENDPOINT, 'azp' => 'client',
                'exp' => $this->now + 600, 'iat' => $this->now, 'scope' => $scope];
            $body = $enc('{"alg":"RS256","typ":"at+jwt"}') . '.' . $enc((string)json_encode($claims));
            openssl_sign($body, $sig, $key, OPENSSL_ALGO_SHA256);
            return $body . '.' . $enc($sig);
        };
        $cfg = $this->allowAll() + ['mode' => 'oauth', 'issuer' => 'https://issuer.example/', 'client_id' => 'client', 'subject' => 'owner'];

        $meta = $this->post('', [], $cfg, ['HTTPS' => 'on'], 'GET', ['metadata' => '1']);
        $this->assertSame(200, $meta->status);
        $this->assertSame(self::ENDPOINT, $meta->decoded()['resource']);
        $this->assertSame(['https://issuer.example/'], $meta->decoded()['authorization_servers']);

        $anon = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], [], $cfg);
        $this->assertSame(401, $anon->status);
        $this->assertStringContainsString('resource_metadata="' . self::ENDPOINT . '?metadata=1"', $anon->headers['WWW-Authenticate']);
        $this->assertStringContainsString('scope="wiki:read"', $anon->headers['WWW-Authenticate']);
        $this->assertSame(401, $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Authorization' => 'Bearer ' . self::TOKEN], $cfg)->status, 'static tokens are not accepted in oauth mode');

        $read = ['Authorization' => 'Bearer ' . $jwt('wiki:read')];
        $names = array_column($this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $read, $cfg)->decoded()['result']['tools'], 'name');
        $this->assertContains('fetch', $names);
        $this->assertNotContains('update-page', $names, 'wiki:read maps to read-only by default (1.0.0 behaviour)');
        $this->assertSame(401, $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Authorization' => 'Bearer ' . $jwt('other')], $cfg)->status);

        $cfg['oauth'] = ['scope_profiles' => ['wiki:read' => 'read-only', 'wiki:write' => 'editor']];
        $call = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'append-page',
            'arguments' => ['title' => 'Tè', 'revision' => $this->wiki->lastRev('Tè'), 'text' => 'x', 'reason' => 'r']]];
        $step = $this->post($call, $read, $cfg);
        $this->assertSame(403, $step->status, 'insufficient scope triggers a step-up challenge');
        $this->assertStringContainsString('error="insufficient_scope"', $step->headers['WWW-Authenticate']);
        $this->assertStringContainsString('scope="wiki:write"', $step->headers['WWW-Authenticate']);
        $ok = $this->post($call, ['Authorization' => 'Bearer ' . $jwt('wiki:read wiki:write')], $cfg);
        $this->assertSame('Success', $ok->decoded()['result']['structuredContent']['result']);

        $hybrid = ['mode' => 'hybrid'] + $cfg;
        $this->assertSame(200, $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Authorization' => 'Bearer ' . self::TOKEN], $hybrid)->status);
        $this->assertSame(200, $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $read, $hybrid)->status);
    }

    public function testOAuthMisconfigurationFailsClosed(): void
    {
        $cfg = ['mode' => 'oauth', 'issuer' => 'https://issuer.example/', 'client_id' => 'client', 'subject' => 'owner'];
        $this->assertSame(503, $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], null, $cfg)->status);
    }

    public function testErrorResponsesDoNotLeakSecrets(): void
    {
        $out = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'fetch', 'arguments' => ['id' => 'Tè']]], null, ['bot_password' => 'Wrong-Secret-Value']);
        $this->assertStringNotContainsString('Wrong-Secret-Value', $out->body);
        $this->assertStringNotContainsString(\MediaWikiMcp\Tests\Support\MockWiki::BOT_PASSWORD, $out->body);
        foreach ($this->errorLog as $line) {
            $this->assertStringNotContainsString('Wrong-Secret-Value', $line);
        }
    }
}
