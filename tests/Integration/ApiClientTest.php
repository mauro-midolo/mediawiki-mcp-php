<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tests\Integration;

use MediaWikiMcp\Tests\Support\McpTestCase;

/** Retries, maxlag, timeouts, caching and API call economy. */
final class ApiClientTest extends McpTestCase
{
    public function testReadsRetryWithBackoff(): void
    {
        $this->wiki->failures = ['timeout', 'http503'];
        $this->assertSame('Tè', $this->good('fetch', ['id' => 'Tè'])['title']);
        $this->assertGreaterThan(0, $this->sleptMs);
        $this->wiki->failures = ['timeout', 'timeout', 'timeout'];
        $this->assertStringContainsString('cURL error', $this->bad('fetch', ['id' => 'Tè']));
    }

    public function testMaxlagIsRetriedAndHonoursRetryAfter(): void
    {
        $this->sleptMs = 0;
        $this->wiki->failures = ['maxlag'];
        $this->good('fetch', ['id' => 'Tè']);
        $this->assertSame(2000, $this->sleptMs, 'Retry-After: 2');
        $this->assertSame('5', $this->wiki->requests[0]['maxlag']);
    }

    public function testWritesAreNotRetriedAfterAmbiguousFailures(): void
    {
        $cfg = ['allow_write' => true];
        $rev = $this->wiki->lastRev('Tè');
        // login token, login, query page, userinfo+token => then the edit fails with a timeout.
        $this->good('fetch', ['id' => 'Tè'], $cfg);
        $wiki = $this->wiki;
        $countBefore = count($wiki->revisions);
        $proxy = new class ($wiki) implements \MediaWikiMcp\MediaWiki\HttpTransport {
            public function __construct(private \MediaWikiMcp\Tests\Support\MockWiki $w)
            {
            }

            public function send(string $method, string $url, array $headers = [], string|array $body = ''): \MediaWikiMcp\MediaWiki\HttpResult
            {
                if (is_string($body) && str_contains($body, 'action=edit')) {
                    $this->w->requests[] = ['action' => 'edit-timeout'];
                    return new \MediaWikiMcp\MediaWiki\HttpResult(0, '', [], \MediaWikiMcp\MediaWiki\HttpResult::ERR_TIMEOUT, 28);
                }
                return $this->w->send($method, $url, $headers, $body);
            }
        };
        $app = new \MediaWikiMcp\Core\Application($this->config($cfg), static fn () => $proxy, fn () => $this->now, static function (): void {
        });
        $req = \MediaWikiMcp\Core\HttpRequest::create('POST', ['Host' => 'wiki.example.org', 'Content-Type' => 'application/json',
            'Authorization' => 'Bearer ' . self::TOKEN], (string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'append-page', 'arguments' => ['title' => 'Tè', 'revision' => $rev, 'text' => 'x', 'reason' => 'r']]]), ['HTTPS' => 'on']);
        $out = $app->handle($req)->decoded();
        $this->assertStringContainsString('Unknown outcome', $out['result']['content'][0]['text']);
        $this->assertCount(1, array_filter($wiki->requests, static fn ($r) => ($r['action'] ?? '') === 'edit-timeout'), 'exactly one attempt');
        $this->assertSame($countBefore, count($wiki->revisions));
    }

    public function testWriteRetriedOnlyOnMaxlag(): void
    {
        $cfg = ['allow_write' => true];
        $rev = $this->wiki->lastRev('Tè');
        $this->good('get-page-info', ['title' => 'Tè'], $cfg);
        $wiki = $this->wiki;
        $proxy = new class ($wiki) implements \MediaWikiMcp\MediaWiki\HttpTransport {
            public int $lagged = 0;

            public function __construct(private \MediaWikiMcp\Tests\Support\MockWiki $w)
            {
            }

            public function send(string $method, string $url, array $headers = [], string|array $body = ''): \MediaWikiMcp\MediaWiki\HttpResult
            {
                if (is_string($body) && str_contains($body, 'action=edit') && $this->lagged++ === 0) {
                    return new \MediaWikiMcp\MediaWiki\HttpResult(200, '{"error":{"code":"maxlag"}}', ['retry-after' => '1']);
                }
                return $this->w->send($method, $url, $headers, $body);
            }
        };
        $app = new \MediaWikiMcp\Core\Application($this->config($cfg), static fn () => $proxy, fn () => $this->now, static function (): void {
        });
        $req = \MediaWikiMcp\Core\HttpRequest::create('POST', ['Host' => 'wiki.example.org', 'Content-Type' => 'application/json',
            'Authorization' => 'Bearer ' . self::TOKEN], (string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'append-page', 'arguments' => ['title' => 'Tè', 'revision' => $rev, 'text' => 'x', 'reason' => 'r']]]), ['HTTPS' => 'on']);
        $out = $app->handle($req)->decoded();
        $this->assertSame('Success', $out['result']['structuredContent']['result']);
        $this->assertSame(2, $proxy->lagged);
    }

    public function testApiErrorsAreReportedWithCodeOnly(): void
    {
        $msg = $this->bad('fetch', ['id' => 'Privata']);
        $this->assertStringStartsWith('MediaWiki: readapidenied', $msg);
        $this->assertStringNotContainsString('mock', $msg, 'error info text from the wiki is not echoed');
    }

    public function testResponseSizeLimit(): void
    {
        $this->wiki->failures = ['toolarge'];
        $this->assertStringContainsString('size limit', $this->bad('fetch', ['id' => 'Tè']));
    }

    public function testCacheAvoidsRepeatedCallsAndIsInvalidatedByWrites(): void
    {
        $cfg = ['cache' => ['enabled' => true], 'allow_write' => true];
        $this->good('fetch', ['id' => 'Tè'], $cfg);
        $requests = count($this->wiki->requests);
        $logins = $this->wiki->logins;
        $this->good('fetch', ['id' => 'Tè'], $cfg);
        $this->assertSame($requests, count($this->wiki->requests), 'served from cache, no login');
        $this->assertSame($logins, $this->wiki->logins);
        $this->good('append-page', ['title' => 'Tè', 'revision' => $this->wiki->lastRev('Tè'), 'text' => ' Nuovo', 'reason' => 'r'], $cfg);
        $this->assertStringEndsWith(' Nuovo', $this->good('fetch', ['id' => 'Tè'], $cfg)['text'], 'write invalidated the cache');
        $this->now += 61;
        $before = count($this->wiki->requests);
        $this->good('fetch', ['id' => 'Tè'], $cfg);
        $this->assertGreaterThan($before, count($this->wiki->requests), 'TTL expired');
    }

    public function testCacheIsIsolatedPerPrincipal(): void
    {
        $other = str_repeat('o', 40);
        $cfg = ['cache' => ['enabled' => true], 'tokens' => [['name' => 'other', 'sha256' => hash('sha256', $other), 'profile' => 'read-only']]];
        $this->good('fetch', ['id' => 'Tè'], $cfg);
        $requests = count($this->wiki->requests);
        $r = $this->post(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'fetch', 'arguments' => ['id' => 'Tè']]],
            ['Authorization' => 'Bearer ' . $other],
            $cfg
        );
        $this->assertSame(200, $r->status);
        $this->assertGreaterThan($requests, count($this->wiki->requests), 'another principal does not share cache entries');
    }

    public function testOneLoginPerHttpRequest(): void
    {
        $this->good('batch-fetch', ['titles' => ['Caffè', 'Tè']]);
        $this->assertSame(1, $this->wiki->logins);
        $loginRequests = array_filter($this->wiki->requests, static fn ($r) => ($r['action'] ?? '') === 'login');
        $this->assertCount(1, $loginRequests);
        foreach ($this->wiki->requests as $r) {
            if (($r['action'] ?? '') === 'login') {
                $this->assertSame('POST', $r['method'], 'passwords are never sent in a URL');
            }
        }
    }
}
