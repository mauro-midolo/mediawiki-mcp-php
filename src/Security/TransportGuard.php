<?php

declare(strict_types=1);

namespace MediaWikiMcp\Security;

use MediaWikiMcp\Config\Config;
use MediaWikiMcp\Core\HttpRequest;

/**
 * Checks HTTPS, the Host header, reverse proxies and the Origin header.
 *
 * Modes (proxy.mode):
 *  - none:            PHP must see HTTPS directly and the Host must match the endpoint.
 *  - managed_key:     a TLS-terminating proxy authenticates with X-MCP-Proxy-Key (1.0.0 behaviour).
 *  - trusted_proxies: REMOTE_ADDR must be a listed proxy; X-Forwarded-Proto/For are then trusted.
 */
final class TransportGuard
{
    private string $clientIp = '';

    public function __construct(private readonly Config $config)
    {
    }

    /** @return array{0: int, 1: string}|null Status and message when the request must be rejected. */
    public function check(HttpRequest $r): ?array
    {
        $host = strtolower(trim($r->header('host') ?? ''));
        $remote = $r->server('REMOTE_ADDR') ?? '';
        $this->clientIp = $remote;
        $mode = $this->config->string('proxy.mode');

        if ($mode === 'managed_key') {
            $file = $this->config->privateFile('proxy-key.php');
            $expected = $file !== null ? (static fn (string $f): mixed => require $f)($file) : null;
            if (!is_string($expected) || !preg_match('/^[0-9a-f]{64}$/D', $expected)) {
                return [503, 'Missing proxy key hash'];
            }
            $key = $r->header('x-mcp-proxy-key') ?? '';
            if (
                $host === '' || $host !== strtolower($this->config->string('proxy.origin_host'))
                || strtolower(trim($r->header('x-forwarded-proto') ?? '')) !== 'https'
                || !preg_match('/^[0-9a-f]{64}$/D', $key)
                || !hash_equals($expected, hash('sha256', $key))
            ) {
                return [403, 'Untrusted proxy'];
            }
            $this->clientIp = $this->forwardedClient($r, []) ?? $remote;
            return null;
        }

        if ($mode === 'trusted_proxies') {
            $trusted = array_values(array_filter($this->config->array('proxy.trusted_proxies'), 'is_string'));
            if (!self::ipInList($remote, $trusted)) {
                return [403, 'Untrusted proxy'];
            }
            if (strtolower(trim($r->header('x-forwarded-proto') ?? '')) !== 'https') {
                return [403, 'HTTPS and configured host required'];
            }
            if (!$this->hostAllowed($host)) {
                return [403, 'HTTPS and configured host required'];
            }
            $this->clientIp = $this->forwardedClient($r, $trusted) ?? $remote;
            return null;
        }

        $https = in_array(strtolower($r->server('HTTPS') ?? ''), ['on', '1'], true)
            || strtolower($r->server('REQUEST_SCHEME') ?? '') === 'https';
        if (!$https || !$this->hostAllowed($host)) {
            return [403, 'HTTPS and configured host required'];
        }
        return null;
    }

    /**
     * Validates the Origin header (DNS rebinding and browser CSRF protection).
     * Requests without Origin (server-to-server clients) are accepted.
     */
    public function originAllowed(HttpRequest $r): bool
    {
        $origin = $r->header('origin');
        if ($origin === null) {
            return true;
        }
        return in_array(rtrim($origin, '/'), $this->config->array('allowed_origins'), true);
    }

    public function clientIp(): string
    {
        return $this->clientIp;
    }

    private function hostAllowed(string $host): bool
    {
        $authority = strtolower((string)parse_url($this->config->endpoint(), PHP_URL_HOST));
        $port = parse_url($this->config->endpoint(), PHP_URL_PORT);
        if ($port !== null && $port !== false) {
            $authority .= ':' . $port;
        }
        $allowed = array_map('strtolower', array_filter($this->config->array('allowed_hosts'), 'is_string'));
        $allowed[] = $authority;
        if ($this->config->string('proxy.origin_host') !== '' && $this->config->string('proxy.mode') !== 'none') {
            $allowed[] = strtolower($this->config->string('proxy.origin_host'));
        }
        return $host !== '' && in_array($host, $allowed, true);
    }

    /**
     * Right-most X-Forwarded-For address that is not a trusted proxy.
     *
     * @param list<string> $trusted
     */
    private function forwardedClient(HttpRequest $r, array $trusted): ?string
    {
        $xff = $r->header('x-forwarded-for');
        if ($xff === null) {
            return null;
        }
        $parts = array_reverse(array_map('trim', explode(',', $xff)));
        foreach ($parts as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                return null;
            }
            if (!self::ipInList($ip, $trusted)) {
                return $ip;
            }
        }
        return null;
    }

    /** @param list<string> $list Addresses or CIDR ranges (IPv4 and IPv6). */
    public static function ipInList(string $ip, array $list): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        foreach ($list as $entry) {
            [$net, $bits] = array_pad(explode('/', $entry, 2), 2, null);
            $netBin = @inet_pton((string)$net);
            if ($netBin === false || strlen($netBin) !== strlen($bin)) {
                continue;
            }
            $max = strlen($bin) * 8;
            $bits = $bits === null ? $max : (ctype_digit($bits) ? (int)$bits : -1);
            if ($bits < 0 || $bits > $max) {
                continue;
            }
            $bytes = intdiv($bits, 8);
            $rem = $bits % 8;
            if (substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
                continue;
            }
            if ($rem === 0) {
                return true;
            }
            $mask = (0xff << (8 - $rem)) & 0xff;
            if ((ord($bin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask)) {
                return true;
            }
        }
        return false;
    }
}
