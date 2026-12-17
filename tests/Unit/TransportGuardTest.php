<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tests\Unit;

use MediaWikiMcp\Config\Config;
use MediaWikiMcp\Core\HttpRequest;
use MediaWikiMcp\Security\TransportGuard;
use PHPUnit\Framework\TestCase;

final class TransportGuardTest extends TestCase
{
    private function guard(array $extra = []): TransportGuard
    {
        return new TransportGuard(new Config(array_replace_recursive([
            'enabled' => true, 'api' => 'https://wiki.example.org/w/api.php', 'endpoint' => 'https://wiki.example.org/mcp/index.php',
            'mode' => 'bearer', 'token_sha256' => str_repeat('a', 64),
        ], $extra), sys_get_temp_dir()));
    }

    public function testDirectMode(): void
    {
        $g = $this->guard();
        $this->assertNull($g->check(HttpRequest::create('POST', ['Host' => 'wiki.example.org'], '', ['HTTPS' => 'on'])));
        $this->assertNull($g->check(HttpRequest::create('POST', ['Host' => 'WIKI.example.org'], '', ['REQUEST_SCHEME' => 'https'])));
        $this->assertSame(403, $g->check(HttpRequest::create('POST', ['Host' => 'wiki.example.org'], '', []))[0]);
        $this->assertSame(403, $g->check(HttpRequest::create('POST', ['Host' => 'evil.example'], '', ['HTTPS' => 'on']))[0]);
        $this->assertSame(403, $g->check(HttpRequest::create('POST', ['Host' => 'wiki.example.org', 'X-Forwarded-Proto' => 'https'], '', []))[0]);
        $extra = $this->guard(['allowed_hosts' => ['mcp.example.org']]);
        $this->assertNull($extra->check(HttpRequest::create('POST', ['Host' => 'mcp.example.org'], '', ['HTTPS' => 'on'])));
    }

    public function testTrustedProxies(): void
    {
        $g = $this->guard(['proxy' => ['mode' => 'trusted_proxies', 'trusted_proxies' => ['10.0.0.0/8', '2001:db8::/32']]]);
        $ok = ['Host' => 'wiki.example.org', 'X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '198.51.100.7, 10.1.1.1'];
        $this->assertNull($g->check(HttpRequest::create('POST', $ok, '', ['REMOTE_ADDR' => '10.0.0.5'])));
        $this->assertSame('198.51.100.7', $g->clientIp(), 'right-most untrusted address');
        $this->assertNull($g->check(HttpRequest::create('POST', $ok, '', ['REMOTE_ADDR' => '2001:db8::1'])));
        $this->assertSame(403, $g->check(HttpRequest::create('POST', $ok, '', ['REMOTE_ADDR' => '192.0.2.1']))[0], 'not a trusted proxy');
        $this->assertSame(403, $g->check(HttpRequest::create('POST', ['X-Forwarded-Proto' => 'http'] + $ok, '', ['REMOTE_ADDR' => '10.0.0.5']))[0]);
        $this->assertSame(403, $g->check(HttpRequest::create('POST', ['Host' => 'evil.example'] + $ok, '', ['REMOTE_ADDR' => '10.0.0.5']))[0]);
        $spoof = ['X-Forwarded-For' => '10.9.9.9, 10.1.1.1'] + $ok;
        $this->assertNull($g->check(HttpRequest::create('POST', $spoof, '', ['REMOTE_ADDR' => '10.0.0.5'])));
        $this->assertSame('10.0.0.5', $g->clientIp(), 'falls back to the proxy address when every hop is trusted');
    }

    public function testCidrMatching(): void
    {
        $this->assertTrue(TransportGuard::ipInList('192.168.1.200', ['192.168.1.128/25']));
        $this->assertFalse(TransportGuard::ipInList('192.168.1.100', ['192.168.1.128/25']));
        $this->assertTrue(TransportGuard::ipInList('127.0.0.1', ['127.0.0.1']));
        $this->assertFalse(TransportGuard::ipInList('127.0.0.1', ['::1']));
        $this->assertFalse(TransportGuard::ipInList('not-an-ip', ['0.0.0.0/0']));
        $this->assertFalse(TransportGuard::ipInList('10.0.0.1', ['10.0.0.0/33']));
        $this->assertTrue(TransportGuard::ipInList('2001:db8:1::5', ['2001:db8::/32']));
    }

    public function testOriginPolicy(): void
    {
        $g = $this->guard();
        $this->assertTrue($g->originAllowed(HttpRequest::create('POST', [])));
        $this->assertFalse($g->originAllowed(HttpRequest::create('POST', ['Origin' => 'https://app.example.org'])));
        $g = $this->guard(['allowed_origins' => ['https://app.example.org']]);
        $this->assertTrue($g->originAllowed(HttpRequest::create('POST', ['Origin' => 'https://app.example.org'])));
        $this->assertFalse($g->originAllowed(HttpRequest::create('POST', ['Origin' => 'https://app.example.org.evil.example'])));
        $this->assertFalse($g->originAllowed(HttpRequest::create('POST', ['Origin' => 'null'])));
    }
}
