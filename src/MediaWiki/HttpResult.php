<?php

declare(strict_types=1);

namespace MediaWikiMcp\MediaWiki;

final class HttpResult
{
    public const ERR_NONE = '';
    public const ERR_TIMEOUT = 'timeout';
    public const ERR_CONNECT = 'connect';
    public const ERR_TLS = 'tls';
    public const ERR_TOO_LARGE = 'too_large';
    public const ERR_PROXY = 'proxy';
    public const ERR_OTHER = 'other';

    /** @param array<string, string> $headers Lower-case names. */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = [],
        public readonly string $error = self::ERR_NONE,
        public readonly int $errno = 0,
    ) {
    }

    public function failed(): bool
    {
        return $this->error !== self::ERR_NONE;
    }

    public function retryAfter(): ?int
    {
        $v = $this->headers['retry-after'] ?? null;
        return is_string($v) && ctype_digit(trim($v)) ? (int)trim($v) : null;
    }
}
