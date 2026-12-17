<?php

declare(strict_types=1);

namespace MediaWikiMcp\Security;

use MediaWikiMcp\Core\Storage;

/**
 * Short-lived, single-use confirmation tickets for destructive operations.
 *
 * Format (75 characters, unchanged from 1.0.0): "<10-digit expiry>.<64 hex HMAC>".
 * The HMAC binds the purpose, the principal and the exact operation snapshot
 * (page, revision, reason, planned changes). A used ticket is recorded in
 * storage so it cannot be replayed, even before it expires.
 */
final class Tickets
{
    public function __construct(
        private readonly Signer $signer,
        private readonly ?Storage $storage,
        private readonly int $ttl,
        private readonly \Closure $clock,
    ) {
    }

    /** @param array<mixed> $snapshot */
    public function issue(string $purpose, string $principal, array $snapshot): array
    {
        $expires = ($this->clock)() + $this->ttl;
        return [
            'ticket' => $expires . '.' . $this->signer->sign('ticket/' . $purpose, [$principal, $snapshot, $expires]),
            'expiresUTC' => gmdate('c', $expires),
        ];
    }

    /** @param array<mixed> $snapshot */
    public function isValid(string $ticket, string $purpose, string $principal, array $snapshot): bool
    {
        if (!preg_match('/^([0-9]{10})\.([0-9a-f]{64})$/D', $ticket, $m)) {
            return false;
        }
        $expires = (int)$m[1];
        $now = ($this->clock)();
        if ($expires < $now || $expires > $now + $this->ttl) {
            return false;
        }
        return $this->signer->verify('ticket/' . $purpose, [$principal, $snapshot, $expires], $m[2]);
    }

    public function canConsume(): bool
    {
        return $this->storage !== null && $this->storage->dir('tickets') !== null;
    }

    /**
     * Marks a ticket as used. Returns false when it was already used or storage is unavailable.
     */
    public function consume(string $ticket): bool
    {
        $dir = $this->storage?->dir('tickets');
        if ($dir === null) {
            return false;
        }
        $this->storage->prune('tickets', 2 * $this->ttl + 60, 50);
        $h = @fopen($dir . '/' . hash('sha256', $ticket), 'x');
        if ($h === false) {
            return false;
        }
        fclose($h);
        return true;
    }
}
