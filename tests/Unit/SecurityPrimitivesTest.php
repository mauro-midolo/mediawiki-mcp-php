<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tests\Unit;

use MediaWikiMcp\Cache\FileCache;
use MediaWikiMcp\Core\Storage;
use MediaWikiMcp\Logging\AuditLogger;
use MediaWikiMcp\Security\RateLimiter;
use MediaWikiMcp\Security\Redactor;
use MediaWikiMcp\Security\Signer;
use MediaWikiMcp\Security\Tickets;
use PHPUnit\Framework\TestCase;

final class SecurityPrimitivesTest extends TestCase
{
    private string $dir;
    private int $now = 1800000000;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mcp-unit-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dir)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($this->dir);
        }
    }

    private function clock(): \Closure
    {
        return fn () => $this->now;
    }

    public function testSignerSeparatesPurposes(): void
    {
        $s = new Signer(str_repeat('k', 32));
        $sig = $s->sign('cursor', ['a']);
        $this->assertTrue($s->verify('cursor', ['a'], $sig));
        $this->assertFalse($s->verify('ticket', ['a'], $sig));
        $this->assertFalse($s->verify('cursor', ['b'], $sig));
        $this->assertFalse((new Signer(str_repeat('j', 32)))->verify('cursor', ['a'], $sig));
        $this->expectException(\InvalidArgumentException::class);
        new Signer('short');
    }

    public function testTicketsBindPrincipalSnapshotAndExpiry(): void
    {
        $t = new Tickets(new Signer(str_repeat('k', 32)), new Storage($this->dir), 300, $this->clock());
        $issued = $t->issue('delete', 'token:a', ['page' => 1]);
        $this->assertMatchesRegularExpression('/^[0-9]{10}\.[0-9a-f]{64}$/', $issued['ticket']);
        $this->assertTrue($t->isValid($issued['ticket'], 'delete', 'token:a', ['page' => 1]));
        $this->assertFalse($t->isValid($issued['ticket'], 'delete', 'token:b', ['page' => 1]), 'other principal');
        $this->assertFalse($t->isValid($issued['ticket'], 'restore', 'token:a', ['page' => 1]), 'other purpose');
        $this->assertFalse($t->isValid($issued['ticket'], 'delete', 'token:a', ['page' => 2]), 'other snapshot');
        $this->now += 301;
        $this->assertFalse($t->isValid($issued['ticket'], 'delete', 'token:a', ['page' => 1]), 'expired');
        $this->now -= 301;
        $this->assertTrue($t->consume($issued['ticket']));
        $this->assertFalse($t->consume($issued['ticket']), 'single use');
    }

    public function testTicketsWithoutStorageCannotBeConsumed(): void
    {
        $t = new Tickets(new Signer(str_repeat('k', 32)), null, 300, $this->clock());
        $this->assertFalse($t->canConsume());
        $this->assertFalse($t->consume($t->issue('x', 'p', [])['ticket']));
    }

    public function testRateLimiterWindows(): void
    {
        $r = new RateLimiter(new Storage($this->dir), $this->clock());
        $this->assertSame(0, $r->hit('k', 2));
        $this->assertSame(0, $r->hit('k', 2));
        $this->assertGreaterThan(0, $r->hit('k', 2));
        $this->assertTrue($r->exceeded('k', 2));
        $this->assertSame(0, $r->hit('other', 2), 'keys are independent');
        $this->assertGreaterThan(0, $r->hit('cost', 5, 60, 6), 'cost above limit');
        $this->now += 60;
        $this->assertSame(0, $r->hit('k', 2), 'new window');
    }

    public function testStorageCreatesPrivateProtectedDirectories(): void
    {
        $s = new Storage($this->dir);
        $dir = $s->dir('cache');
        $this->assertNotNull($dir);
        $this->assertFileExists($this->dir . '/.htaccess');
        $this->assertFileExists($dir . '/index.html');
        $this->assertNull($s->dir('../escape'));
        $secret = $s->generatedSecret();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string)$secret);
        $this->assertSame($secret, $s->generatedSecret(), 'stable');
    }

    public function testFileCacheTtlTamperingAndInvalidation(): void
    {
        $signer = new Signer(str_repeat('k', 32));
        $cache = new FileCache(new Storage($this->dir), $signer, true, $this->clock());
        $cache->set('scope', 'key', ['v' => 1], 60);
        $this->assertSame(['v' => 1], $cache->get('scope', 'key'));
        $this->assertNull($cache->get('other-scope', 'key'), 'isolated by scope');
        $files = glob($this->dir . '/cache/*.json') ?: [];
        $this->assertCount(1, $files);
        $entry = json_decode((string)file_get_contents($files[0]), true);
        $entry['v'] = json_encode(['v' => 2]);
        file_put_contents($files[0], json_encode($entry));
        $this->assertNull((new FileCache(new Storage($this->dir), $signer, true, $this->clock()))->get('scope', 'key'), 'tampered entry rejected');

        $cache->set('scope', 'key', ['v' => 3], 60);
        $this->now += 61;
        $this->assertNull($cache->get('scope', 'key'), 'expired');
        $this->now -= 61;
        $cache->set('scope', 'key', ['v' => 4], 60);
        $cache->invalidateAll();
        $this->assertNull($cache->get('scope', 'key'), 'invalidated after writes');
        $this->assertFalse((new FileCache(new Storage($this->dir), $signer, false, $this->clock()))->enabled());
    }

    public function testRedactorRemovesSecrets(): void
    {
        $out = Redactor::redact(['bot_password' => 'p', 'token' => 't', 'ticket' => 'x', 'Authorization' => 'Bearer abc',
            'text' => 'long wikitext', 'title' => 'Caffè', 'nested' => ['secret_key' => 's', 'ok' => 1]]);
        $this->assertSame('[redacted]', $out['bot_password']);
        $this->assertSame('[redacted]', $out['token']);
        $this->assertSame('[redacted]', $out['ticket']);
        $this->assertSame('[redacted]', $out['Authorization']);
        $this->assertSame('[13 bytes]', $out['text']);
        $this->assertSame('Caffè', $out['title']);
        $this->assertSame('[redacted]', $out['nested']['secret_key']);
        $this->assertSame('x Bearer [redacted] y', Redactor::scrub('x Bearer abc.def y'));
        $this->assertStringNotContainsString(str_repeat('a', 64), Redactor::scrub('key ' . str_repeat('a', 64)));
    }

    public function testAuditLogIsRedactedAndHashesIp(): void
    {
        $storage = new Storage($this->dir);
        $log = new AuditLogger(true, '', $storage, true, 'salt');
        $log->log('tool', ['ip' => '203.0.113.9', 'arguments' => ['title' => 'A', 'base64' => 'QUJD', 'ticket' => '123']]);
        $files = glob($this->dir . '/logs/audit-*.log') ?: [];
        $this->assertCount(1, $files);
        $line = (string)file_get_contents($files[0]);
        $this->assertStringNotContainsString('203.0.113.9', $line);
        $this->assertStringNotContainsString('QUJD', $line);
        $this->assertStringNotContainsString('"123"', $line);
        $this->assertStringContainsString('"title":"A"', $line);
        (new AuditLogger(false, '', $storage, true, 'salt'))->log('x', []);
        $this->assertSame(1, substr_count((string)file_get_contents($files[0]), "\n"), 'disabled logger writes nothing');
    }
}
