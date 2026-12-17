<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Real HTTP round trips: the MCP endpoint (src/index.php) and the simulated
 * wiki both run under "php -S" on loopback addresses. The MCP server sits
 * behind a "trusted proxy" (the test client) that terminates TLS.
 */
final class EndToEndTest extends TestCase
{
    private const TOKEN = 'e2e-token-0123456789abcdef0123456789abcdef';

    /** @var list<resource> */
    private array $procs = [];
    private string $dir;
    private int $mcpPort;

    protected function setUp(): void
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open unavailable');
        }
        $this->dir = sys_get_temp_dir() . '/mcp-e2e-' . bin2hex(random_bytes(5));
        mkdir($this->dir . '/storage', 0700, true);
        $wikiPort = $this->start(dirname(__DIR__) . '/Support/mock-wiki-server.php', ['MOCK_WIKI_STATE' => $this->dir . '/wiki.state']);
        $config = [
            'enabled' => true,
            'api' => "http://127.0.0.1:$wikiPort/api.php",
            'endpoint' => 'https://wiki.example.org/mcp/index.php',
            'bot_user' => 'ExampleBot@MCP',
            'bot_password' => 'mock-password',
            'mode' => 'bearer',
            'tokens' => [['name' => 'e2e', 'sha256' => hash('sha256', self::TOKEN), 'profile' => 'editor']],
            'allow_write' => true,
            'proxy' => ['mode' => 'trusted_proxies', 'trusted_proxies' => ['127.0.0.1', '::1']],
            'http' => ['allow_insecure_loopback' => true],
            'storage_path' => $this->dir . '/storage',
            'secret_key' => str_repeat('ab', 32),
            'diagnostics' => ['enabled' => false],
        ];
        file_put_contents($this->dir . '/config.php', '<?php return ' . var_export($config, true) . ';');
        $this->mcpPort = $this->start(null, ['MEDIAWIKI_MCP_CONFIG' => $this->dir . '/config.php'], dirname(__DIR__, 2) . '/src');
    }

    protected function tearDown(): void
    {
        foreach ($this->procs as $p) {
            proc_terminate($p);
            proc_close($p);
        }
        if (isset($this->dir) && is_dir($this->dir)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($this->dir);
        }
    }

    private function start(?string $script, array $env, ?string $docroot = null): int
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string)stream_socket_get_name($sock, false);
        fclose($sock);
        $port = (int)substr($name, strrpos($name, ':') + 1);
        $cmd = [PHP_BINARY, '-S', "127.0.0.1:$port"];
        if ($docroot !== null) {
            $cmd[] = '-t';
            $cmd[] = $docroot;
        }
        if ($script !== null) {
            $cmd[] = $script;
        }
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $proc = proc_open($cmd, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, null, $env + getenv());
        $this->assertIsResource($proc);
        $this->procs[] = $proc;
        for ($i = 0; $i < 50; $i++) {
            $c = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($c) {
                fclose($c);
                return $port;
            }
            usleep(100000);
        }
        $this->fail("server on port $port did not start");
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private function request(string $method, string $path, string $body = '', array $headers = []): array
    {
        $headers += ['Host' => 'wiki.example.org', 'X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '198.51.100.20',
            'Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . self::TOKEN];
        $headers = array_filter($headers, static fn ($v) => $v !== null);
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = "$k: $v";
        }
        $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $lines), 'content' => $body,
            'ignore_errors' => true, 'timeout' => 20]]);
        // stream_get_meta_data() instead of $http_response_header, which PHP 8.5 deprecates.
        $fp = @fopen("http://127.0.0.1:{$this->mcpPort}$path", 'r', false, $ctx);
        $out = '';
        $raw = [];
        if ($fp !== false) {
            $raw = (array)(stream_get_meta_data($fp)['wrapper_data'] ?? []);
            $out = (string)stream_get_contents($fp);
            fclose($fp);
        }
        $status = 0;
        $respHeaders = [];
        foreach ($raw as $h) {
            if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) {
                $status = (int)$m[1];
            } elseif (str_contains($h, ':')) {
                [$k, $v] = explode(':', $h, 2);
                $respHeaders[strtolower(trim($k))] = trim($v);
            }
        }
        return [$status, $respHeaders, $out];
    }

    private function rpc(string $method, array $params = []): array
    {
        [$status, , $body] = $this->request('POST', '/index.php', (string)json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => (object)$params]));
        $this->assertSame(200, $status, $body);
        return json_decode($body, true);
    }

    public function testFullHttpRoundTrip(): void
    {
        $init = $this->rpc('initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'e2e', 'version' => '1']]);
        $this->assertSame('2025-11-25', $init['result']['protocolVersion']);
        $names = array_column($this->rpc('tools/list')['result']['tools'], 'name');
        $this->assertContains('update-page-section', $names);
        $this->assertNotContains('delete-page', $names);

        $page = $this->rpc('tools/call', ['name' => 'fetch', 'arguments' => ['id' => 'Caffè']])['result']['structuredContent'];
        $this->assertSame('Caffè', $page['title']);
        $edit = $this->rpc('tools/call', ['name' => 'append-page', 'arguments' => ['title' => 'Caffè', 'revision' => $page['metadata']['revision'],
            'text' => "\nE2E", 'reason' => 'e2e']])['result']['structuredContent'];
        $this->assertSame('Success', $edit['result']);
        $again = $this->rpc('tools/call', ['name' => 'fetch', 'arguments' => ['id' => 'Caffè']])['result']['structuredContent'];
        $this->assertStringEndsWith("\nE2E", $again['text']);

        [$status, $headers] = $this->request('POST', '/index.php', '{}', ['Authorization' => null]);
        $this->assertSame(401, $status);
        $this->assertSame('Bearer', $headers['www-authenticate']);
        $this->assertSame('no-store', $headers['cache-control']);
        [$status, $headers] = $this->request('GET', '/index.php');
        $this->assertSame(405, $status);
        $this->assertSame('POST', $headers['allow']);
        [$status] = $this->request('POST', '/index.php', '{}', ['X-Forwarded-Proto' => 'http']);
        $this->assertSame(403, $status);
        [$status] = $this->request('POST', '/index.php', '{}', ['Host' => 'evil.example']);
        $this->assertSame(403, $status);
        [$status] = $this->request('GET', '/diagnostics.php');
        $this->assertSame(404, $status, 'diagnostics are disabled by default');
    }

    public function testModernProtocolOverHttp(): void
    {
        $body = (string)json_encode(['jsonrpc' => '2.0', 'id' => 'd', 'method' => 'server/discover', 'params' => ['_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass()]]]);
        [$status, , $out] = $this->request('POST', '/index.php', $body, ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'server/discover']);
        $this->assertSame(200, $status, $out);
        $this->assertContains('2026-07-28', json_decode($out, true)['result']['supportedVersions']);
        [$status, , $out] = $this->request('POST', '/index.php', $body, ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/list']);
        $this->assertSame(400, $status);
        $this->assertSame(-32020, json_decode($out, true)['error']['code']);
    }
}
