<?php

declare(strict_types=1);

namespace MediaWikiMcp\Cache;

use MediaWikiMcp\Core\Json;
use MediaWikiMcp\Core\Storage;
use MediaWikiMcp\Security\Signer;

/**
 * Optional filesystem cache for read-only MediaWiki responses.
 *
 * - Entries are isolated by a scope key (principal and permissions).
 * - Entries are HMAC-signed, so a tampered file on shared storage is ignored.
 * - A global generation counter is bumped after every write, which
 *   invalidates every cached read at once without scanning files.
 */
final class FileCache
{
    private ?int $generation = null;

    public function __construct(
        private readonly ?Storage $storage,
        private readonly Signer $signer,
        private readonly bool $enabled,
        private readonly \Closure $clock,
    ) {
    }

    public function enabled(): bool
    {
        return $this->enabled && $this->storage !== null && $this->storage->dir('cache') !== null;
    }

    public function get(string $scope, string $key): mixed
    {
        if (!$this->enabled()) {
            return null;
        }
        $file = $this->file($scope, $key);
        $raw = @file_get_contents($file);
        if (!is_string($raw)) {
            return null;
        }
        $entry = json_decode($raw, true);
        if (!is_array($entry) || !is_int($entry['e'] ?? null) || !is_string($entry['v'] ?? null) || !is_string($entry['s'] ?? null)) {
            return null;
        }
        if ($entry['e'] < ($this->clock)() || !$this->signer->verify('cache', [basename($file), $entry['e'], $entry['v']], $entry['s'])) {
            @unlink($file);
            return null;
        }
        return json_decode($entry['v'], true);
    }

    public function set(string $scope, string $key, mixed $value, int $ttl): void
    {
        if (!$this->enabled() || $ttl <= 0) {
            return;
        }
        if (random_int(1, 100) === 1) {
            $this->storage->prune('cache', 86400);
        }
        $file = $this->file($scope, $key);
        $expires = ($this->clock)() + $ttl;
        $v = Json::encode($value);
        $this->storage->writeAtomic($file, Json::encode([
            'e' => $expires,
            'v' => $v,
            's' => $this->signer->sign('cache', [basename($file), $expires, $v]),
        ]));
    }

    /** Invalidates every cached entry (called after any successful or ambiguous write). */
    public function invalidateAll(): void
    {
        if (!$this->enabled()) {
            return;
        }
        $file = $this->storage->dir('cache') . '/generation';
        $this->generation = $this->storage->locked($file, static function (string $raw): array {
            $next = (int)trim($raw) + 1;
            return [(string)$next, $next];
        });
    }

    private function file(string $scope, string $key): string
    {
        if ($this->generation === null) {
            $raw = @file_get_contents($this->storage->dir('cache') . '/generation');
            $this->generation = is_string($raw) ? (int)trim($raw) : 0;
        }
        return $this->storage->dir('cache') . '/' . hash('sha256', $this->generation . '|' . $scope . '|' . $key) . '.json';
    }
}
