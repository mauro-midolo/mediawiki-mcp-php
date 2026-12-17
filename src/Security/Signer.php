<?php

declare(strict_types=1);

namespace MediaWikiMcp\Security;

use MediaWikiMcp\Core\Json;

/** HMAC-SHA256 signatures with per-purpose derived keys. */
final class Signer
{
    public function __construct(private readonly string $secret)
    {
        if (strlen($secret) < 32) {
            throw new \InvalidArgumentException('Signing secret too short');
        }
    }

    public function sign(string $purpose, mixed $data): string
    {
        $key = hash_hmac('sha256', 'mediawiki-mcp/v1/' . $purpose, $this->secret, true);
        return hash_hmac('sha256', Json::encode($data), $key);
    }

    public function verify(string $purpose, mixed $data, string $signature): bool
    {
        return hash_equals($this->sign($purpose, $data), $signature);
    }
}
