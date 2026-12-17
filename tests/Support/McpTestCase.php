<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tests\Support;

use MediaWikiMcp\Config\Config;
use MediaWikiMcp\Core\Application;
use MediaWikiMcp\Core\HttpRequest;
use MediaWikiMcp\Core\HttpResponse;
use MediaWikiMcp\Logging\ErrorLogger;
use MediaWikiMcp\Security\InputValidator;
use PHPUnit\Framework\TestCase;

/** Runs the real Application in-process against the simulated wiki. */
abstract class McpTestCase extends TestCase
{
    protected const TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    protected const ENDPOINT = 'https://wiki.example.org/mcp/index.php';

    protected MockWiki $wiki;
    protected string $dir;
    protected int $now = 1800000000;
    /** @var array<string, mixed> */
    protected array $overrides = [];
    /** @var list<string> */
    protected array $errorLog = [];
    protected int $sleptMs = 0;

    protected function setUp(): void
    {
        $this->wiki = new MockWiki();
        $this->dir = sys_get_temp_dir() . '/mcp-test-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/config', 0700, true);
        ErrorLogger::$sink = function (string $line): void {
            $this->errorLog[] = $line;
        };
    }

    protected function tearDown(): void
    {
        ErrorLogger::$sink = null;
        self::rmdir($this->dir);
    }

    protected static function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    /** @return array<string, mixed> */
    protected function baseConfig(): array
    {
        return [
            'enabled' => true,
            'api' => 'https://wiki.example.org/w/api.php',
            'endpoint' => self::ENDPOINT,
            'bot_user' => MockWiki::BOT_USER,
            'bot_password' => MockWiki::BOT_PASSWORD,
            'mode' => 'bearer',
            'token_sha256' => hash('sha256', self::TOKEN),
            'storage_path' => $this->dir . '/storage',
            'secret_key' => str_repeat('5e', 32),
        ];
    }

    protected function config(array $overrides = []): Config
    {
        return new Config(array_replace_recursive($this->baseConfig(), $this->overrides, $overrides), $this->dir . '/config');
    }

    protected function app(array $overrides = []): Application
    {
        return new Application(
            $this->config($overrides),
            fn () => $this->wiki,
            fn () => $this->now,
            function (int $ms): void {
                $this->sleptMs += $ms;
            },
        );
    }

    /**
     * @param array<string, string>|null $headers Defaults to a valid bearer request.
     * @param array<string, mixed> $vars Server variables (HTTPS on by default).
     */
    protected function post(mixed $body, ?array $headers = null, array $overrides = [], array $vars = ['HTTPS' => 'on', 'REMOTE_ADDR' => '203.0.113.9'], string $method = 'POST', array $query = []): HttpResponse
    {
        $headers ??= ['Authorization' => 'Bearer ' . self::TOKEN];
        $headers += ['Host' => 'wiki.example.org', 'Content-Type' => 'application/json'];
        $raw = is_string($body) ? $body : json_encode($body);
        return $this->app($overrides)->handle(HttpRequest::create($method, $headers, (string)$raw, $vars, $query));
    }

    /** @return array<string, mixed> Decoded JSON-RPC response. */
    protected function rpc(string $method, array|object $params = [], array $overrides = [], ?array $headers = null, int $status = 200): array
    {
        $r = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object)$params], $headers, $overrides);
        $this->assertSame($status, $r->status, $r->body);
        return $r->decoded() ?? [];
    }

    /** @return array<string, mixed> JSON-RPC response of tools/call. */
    protected function call(string $tool, array $args = [], array $overrides = []): array
    {
        return $this->rpc('tools/call', ['name' => $tool, 'arguments' => (object)$args], $overrides);
    }

    /** @return array<string, mixed> structuredContent of a successful call. */
    protected function good(string $tool, array $args = [], array $overrides = []): array
    {
        $out = $this->call($tool, $args, $overrides);
        $this->assertArrayHasKey('result', $out, json_encode($out) ?: '');
        $this->assertArrayNotHasKey('isError', $out['result'], json_encode($out) ?: '');
        $this->assertArrayHasKey('structuredContent', $out['result']);
        $this->assertSame($out['result']['structuredContent'], json_decode($out['result']['content'][0]['text'], true));
        $schema = $this->outputSchemas()[$tool] ?? null;
        $this->assertNotNull($schema, "missing outputSchema for $tool");
        $asJson = json_decode($out['result']['content'][0]['text'], false);
        $this->assertNull(InputValidator::validate($schema, $asJson, 'result', false), "$tool output violates its outputSchema");
        return $out['result']['structuredContent'];
    }

    /** @var array<string, array<string, mixed>>|null */
    private ?array $schemas = null;

    /** @return array<string, array<string, mixed>> */
    private function outputSchemas(): array
    {
        if ($this->schemas === null) {
            $wiki = $this->wiki;
            $this->schemas = [];
            $tools = $this->rpc('tools/list', [], $this->allowAll(), ['Authorization' => 'Bearer ' . self::TOKEN, 'MCP-Protocol-Version' => '2025-11-25']);
            foreach ($tools['result']['tools'] as $t) {
                $this->schemas[$t['name']] = json_decode((string)json_encode($t['outputSchema']), true);
            }
            $this->wiki = $wiki;
        }
        return $this->schemas;
    }

    /** Asserts a failure (protocol error or tool error) and returns its message. */
    protected function bad(string $tool, array $args = [], array $overrides = [], string $why = ''): string
    {
        $out = $this->call($tool, $args, $overrides);
        if (isset($out['error'])) {
            return (string)$out['error']['message'];
        }
        $this->assertTrue($out['result']['isError'] ?? false, $why . ' ' . (json_encode($out) ?: ''));
        return (string)$out['result']['content'][0]['text'];
    }

    /** @return list<string> */
    protected function toolNames(array $overrides = []): array
    {
        return array_column($this->rpc('tools/list', [], $overrides)['result']['tools'], 'name');
    }

    protected function allowAll(): array
    {
        return ['allow_write' => true, 'allow_upload' => true, 'allow_restore' => true, 'allow_delete' => true];
    }
}
