<?php

declare(strict_types=1);

namespace MediaWikiMcp\Tests\Integration;

use MediaWikiMcp\Config\Config;
use MediaWikiMcp\MediaWiki\ApiClient;
use MediaWikiMcp\MediaWiki\CurlTransport;
use MediaWikiMcp\MediaWiki\HttpResult;
use MediaWikiMcp\Tools\ToolError;
use PHPUnit\Framework\TestCase;

/**
 * Exercises CurlTransport against a real local HTTPS server with an
 * ephemeral self-signed certificate: verification, host name checks,
 * private CA bundles, redirects and protocol restrictions.
 */
final class TlsTransportTest extends TestCase
{
    private static string $dir;
    /** @var resource|null */
    private static $proc = null;
    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('openssl_pkey_new') || !function_exists('curl_init')) {
            return;
        }
        self::$dir = sys_get_temp_dir() . '/mcp-tls-' . bin2hex(random_bytes(5));
        mkdir(self::$dir, 0700, true);
        $conf = self::$dir . '/openssl.cnf';
        file_put_contents($conf, "[req]\ndistinguished_name=dn\n[dn]\n[ext]\nsubjectAltName=DNS:localhost,IP:127.0.0.1\nbasicConstraints=critical,CA:TRUE\n");
        $opts = ['config' => $conf, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'digest_alg' => 'sha256', 'x509_extensions' => 'ext'];
        $key = openssl_pkey_new($opts);
        if ($key === false) {
            return;
        }
        $csr = openssl_csr_new(['commonName' => 'localhost'], $key, $opts);
        $cert = $csr === false ? false : openssl_csr_sign($csr, null, $key, 1, $opts, random_int(1, PHP_INT_MAX));
        if ($cert === false) {
            return;
        }
        openssl_x509_export($cert, $pem);
        openssl_pkey_export($key, $keyPem, null, ['config' => $conf]);
        file_put_contents(self::$dir . '/cert.pem', $pem);
        file_put_contents(self::$dir . '/key.pem', $keyPem);
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        self::$proc = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Support/tls-server.php', self::$dir . '/cert.pem', self::$dir . '/key.pem', self::$dir . '/port'],
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
            $pipes
        ) ?: null;
        for ($i = 0; $i < 50 && !is_file(self::$dir . '/port'); $i++) {
            usleep(100000);
        }
        self::$port = (int)@file_get_contents(self::$dir . '/port');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$proc !== null) {
            proc_terminate(self::$proc);
            proc_close(self::$proc);
        }
        if (isset(self::$dir) && is_dir(self::$dir)) {
            array_map('unlink', glob(self::$dir . '/*') ?: []);
            rmdir(self::$dir);
        }
    }

    protected function setUp(): void
    {
        if (self::$port === 0) {
            $this->markTestSkipped('Local TLS server unavailable (OpenSSL or proc_open missing).');
        }
    }

    private function config(string $api, array $http = []): Config
    {
        return new Config(['enabled' => true, 'api' => $api, 'endpoint' => 'https://mcp.example.org/index.php', 'mode' => 'none',
            'maxlag' => 0, 'http' => $http + ['timeout' => 5, 'connect_timeout' => 3], 'retry' => ['max_attempts' => 1]], sys_get_temp_dir());
    }

    public function testUntrustedCertificateIsRejected(): void
    {
        $r = (new CurlTransport($this->config('https://localhost:' . self::$port . '/api.php')))->send('GET', 'https://localhost:' . self::$port . '/api.php');
        $this->assertSame(HttpResult::ERR_TLS, $r->error, 'self-signed certificate must fail without the CA file');
        $client = new ApiClient($this->config('https://localhost:' . self::$port . '/api.php'), new CurlTransport($this->config('https://localhost:' . self::$port . '/api.php')));
        try {
            $client->read(['meta' => 'siteinfo']);
            $this->fail('expected TLS failure');
        } catch (ToolError $e) {
            $this->assertStringContainsString('TLS verification', $e->getMessage());
        }
    }

    public function testPrivateCaBundleIsAccepted(): void
    {
        $api = 'https://localhost:' . self::$port . '/api.php';
        $cfg = $this->config($api, ['ca_file' => self::$dir . '/cert.pem']);
        $r = (new CurlTransport($cfg))->send('GET', $api);
        $this->assertSame(200, $r->status, $r->error . ' ' . $r->errno);
        $this->assertSame('1.43.1', (new ApiClient($cfg, new CurlTransport($cfg)))->version());
    }

    public function testHostNameMismatchIsRejected(): void
    {
        $api = 'https://wiki.example.org:' . self::$port . '/api.php';
        $cfg = $this->config($api, ['ca_file' => self::$dir . '/cert.pem', 'connect_to' => ['wiki.example.org:' . self::$port . ':127.0.0.1:' . self::$port]]);
        $r = (new CurlTransport($cfg))->send('GET', $api);
        $this->assertSame(HttpResult::ERR_TLS, $r->error, 'certificate is for localhost, not wiki.example.org');
    }

    public function testRedirectsAreNotFollowed(): void
    {
        $cfg = $this->config('https://localhost:' . self::$port . '/api.php', ['ca_file' => self::$dir . '/cert.pem']);
        $r = (new CurlTransport($cfg))->send('GET', 'https://localhost:' . self::$port . '/redirect');
        $this->assertSame(302, $r->status);
        $this->assertSame('', $r->body);
    }

    public function testPlainHttpIsRefused(): void
    {
        $cfg = $this->config('https://localhost:' . self::$port . '/api.php');
        $r = (new CurlTransport($cfg))->send('GET', 'http://127.0.0.1:' . self::$port . '/api.php');
        $this->assertTrue($r->failed(), 'http:// is not an allowed protocol');
    }
}
