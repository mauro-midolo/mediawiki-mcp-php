<?php

declare(strict_types=1);

namespace MediaWikiMcp\Security;

use MediaWikiMcp\Core\Storage;

/**
 * Fixed-window rate limiter backed by small locked files.
 * Keys are hashed, so client identifiers never appear in file names.
 */
final class RateLimiter
{
    public function __construct(private readonly Storage $storage, private readonly \Closure $clock)
    {
    }

    /**
     * Counts one hit for $key. Returns 0 when allowed, otherwise the number of
     * seconds until the window resets.
     *
     * @throws \RuntimeException When storage is not usable.
     */
    public function hit(string $key, int $limit, int $window = 60, int $cost = 1): int
    {
        if ($limit <= 0) {
            return 0;
        }
        $dir = $this->storage->dir('ratelimit');
        if ($dir === null) {
            throw new \RuntimeException('Rate limit storage unavailable');
        }
        if (random_int(1, 200) === 1) {
            $this->storage->prune('ratelimit', 3600);
        }
        $now = ($this->clock)();
        $slot = intdiv($now, $window);
        return $this->storage->locked($dir . '/' . hash('sha256', $key), static function (string $raw) use ($slot, $limit, $cost, $now, $window) {
            $state = json_decode($raw, true);
            $count = is_array($state) && ($state['slot'] ?? null) === $slot ? (int)$state['count'] : 0;
            if ($count + $cost > $limit) {
                return [$raw, max(1, ($slot + 1) * $window - $now)];
            }
            return [json_encode(['slot' => $slot, 'count' => $count + $cost]), 0];
        });
    }

    /** Returns true when $key is currently over $limit, without counting a hit. */
    public function exceeded(string $key, int $limit, int $window = 60): bool
    {
        $dir = $this->storage->dir('ratelimit');
        if ($dir === null || $limit <= 0) {
            return false;
        }
        $raw = @file_get_contents($dir . '/' . hash('sha256', $key));
        $state = is_string($raw) ? json_decode($raw, true) : null;
        $slot = intdiv(($this->clock)(), $window);
        return is_array($state) && ($state['slot'] ?? null) === $slot && (int)$state['count'] >= $limit;
    }
}
