<?php

declare(strict_types=1);

namespace MediaWikiMcp\MediaWiki;

/** Outbound HTTP abstraction; CurlTransport in production, a simulated wiki in tests. */
interface HttpTransport
{
    /**
     * @param array<string, string> $headers
     * @param string|array<string, mixed> $body URL-encoded string, or an array for multipart uploads.
     */
    public function send(string $method, string $url, array $headers = [], string|array $body = ''): HttpResult;
}
