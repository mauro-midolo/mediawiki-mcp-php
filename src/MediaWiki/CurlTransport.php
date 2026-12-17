<?php

declare(strict_types=1);

namespace MediaWikiMcp\MediaWiki;

use MediaWikiMcp\Config\Config;

/**
 * cURL transport with strict TLS verification.
 *
 * - Certificate and host name checks cannot be disabled; a private CA can be
 *   added with http.ca_file.
 * - Redirects are never followed (SSRF and credential leak protection).
 * - Only HTTPS is allowed, except plain HTTP to a loopback API when
 *   http.allow_insecure_loopback is explicitly enabled.
 * - Response bodies are capped at limits.max_response_bytes.
 * - One handle per request keeps the MediaWiki session cookies in memory only.
 */
final class CurlTransport implements HttpTransport
{
    private ?\CurlHandle $ch = null;

    public function __construct(private readonly Config $config)
    {
    }

    public function send(string $method, string $url, array $headers = [], string|array $body = ''): HttpResult
    {
        $ch = $this->handle();
        $max = $this->config->int('limits.max_response_bytes', 2097152);
        $buffer = '';
        $tooLarge = false;
        $responseHeaders = [];
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = $k . ': ' . str_replace(["\r", "\n"], '', $v);
        }
        $opts = [
            CURLOPT_URL => $url,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $this->config->int('http.connect_timeout', 4),
            CURLOPT_TIMEOUT => $this->config->int('http.timeout', 12),
            CURLOPT_USERAGENT => 'MediaWikiMCP-PHP/' . MEDIAWIKI_MCP_VERSION . ' (+https://github.com/mauro-midolo/mediawiki-mcp-php)',
            CURLOPT_HTTP_VERSION => match ($this->config->string('http.http_version')) {
                '2' => CURL_HTTP_VERSION_2TLS,
                'auto' => CURL_HTTP_VERSION_NONE,
                default => CURL_HTTP_VERSION_1_1,
            },
            CURLOPT_WRITEFUNCTION => static function ($h, string $data) use (&$buffer, &$tooLarge, $max): int {
                if (strlen($buffer) + strlen($data) > $max) {
                    $tooLarge = true;
                    return 0;
                }
                $buffer .= $data;
                return strlen($data);
            },
            CURLOPT_HEADERFUNCTION => static function ($h, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ];
        $allowHttp = $this->config->bool('http.allow_insecure_loopback') && str_starts_with($url, 'http://');
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $opts[constant('CURLOPT_PROTOCOLS_STR')] = $allowHttp ? 'http' : 'https';
        } else {
            $opts[CURLOPT_PROTOCOLS] = $allowHttp ? CURLPROTO_HTTP : CURLPROTO_HTTPS;
        }
        $ca = $this->config->string('http.ca_file');
        if ($ca !== '') {
            $opts[CURLOPT_CAINFO] = $ca;
        }
        $connectTo = array_values(array_filter($this->config->array('http.connect_to'), 'is_string'));
        if ($connectTo !== []) {
            $opts[CURLOPT_CONNECT_TO] = $connectTo;
        }
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = $body;
        } else {
            $opts[CURLOPT_HTTPGET] = true;
        }
        if (!curl_setopt_array($ch, $opts)) {
            return new HttpResult(0, '', [], HttpResult::ERR_OTHER);
        }
        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($ok === false) {
            $errno = curl_errno($ch);
            $kind = match (true) {
                $tooLarge => HttpResult::ERR_TOO_LARGE,
                $errno === 28 => HttpResult::ERR_TIMEOUT,
                (int)curl_getinfo($ch, CURLINFO_HTTP_CONNECTCODE) === 403 => HttpResult::ERR_PROXY,
                // Couldn't resolve proxy/host, couldn't connect, got nothing, send/receive error.
                in_array($errno, [5, 6, 7, 52, 55, 56], true) => HttpResult::ERR_CONNECT,
                // TLS handshake, certificate and CA bundle errors.
                in_array($errno, [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91], true) => HttpResult::ERR_TLS,
                default => HttpResult::ERR_OTHER,
            };
            return new HttpResult($status, '', $responseHeaders, $kind, $errno);
        }
        return new HttpResult($status, $buffer, $responseHeaders);
    }

    private function handle(): \CurlHandle
    {
        if ($this->ch === null) {
            $ch = curl_init();
            if ($ch === false) {
                throw new \RuntimeException('Unable to initialise cURL');
            }
            curl_setopt($ch, CURLOPT_COOKIEFILE, ''); // In-memory cookie engine, never written to disk.
            $this->ch = $ch;
        }
        return $this->ch;
    }
}
