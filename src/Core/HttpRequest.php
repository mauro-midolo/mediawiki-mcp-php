<?php

declare(strict_types=1);

namespace MediaWikiMcp\Core;

/** Immutable view of the incoming HTTP request. */
final class HttpRequest
{
    /** @var array<string, string> Lower-case header name => value. */
    private array $headers = [];

    /**
     * @param array<string, mixed> $server $_SERVER-style variables.
     * @param array<string, string> $query
     */
    public function __construct(
        public readonly string $method,
        array $server,
        public readonly string $body = '',
        public readonly array $query = [],
        private readonly array $serverVars = [],
    ) {
        foreach ($server as $k => $v) {
            if (!is_string($v)) {
                continue;
            }
            if (str_starts_with($k, 'HTTP_')) {
                $this->headers[strtolower(str_replace('_', '-', substr($k, 5)))] = $v;
            } elseif (in_array($k, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $this->headers[strtolower(str_replace('_', '-', $k))] = $v;
            }
        }
        // Some Apache setups expose Authorization only after a rewrite.
        if (!isset($this->headers['authorization']) && is_string($server['REDIRECT_HTTP_AUTHORIZATION'] ?? null)) {
            $this->headers['authorization'] = $server['REDIRECT_HTTP_AUTHORIZATION'];
        }
    }

    /** @param array<string, mixed> $server */
    public static function fromGlobals(array $server, string $body, array $query = []): self
    {
        $method = strtoupper(is_string($server['REQUEST_METHOD'] ?? null) ? $server['REQUEST_METHOD'] : 'GET');
        return new self($method, $server, $body, $query, $server);
    }

    /**
     * Build a request from explicit headers (tests and tools).
     *
     * @param array<string, string> $headers
     * @param array<string, mixed> $vars Additional server variables such as HTTPS or REMOTE_ADDR.
     */
    public static function create(string $method, array $headers, string $body = '', array $vars = [], array $query = []): self
    {
        $server = $vars;
        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            $server[in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_' . $key] = $value;
        }
        return new self(strtoupper($method), $server, $body, $query, $server);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function hasHeader(string $name): bool
    {
        return isset($this->headers[strtolower($name)]);
    }

    public function server(string $name): ?string
    {
        $v = $this->serverVars[$name] ?? null;
        return is_string($v) ? $v : null;
    }
}
