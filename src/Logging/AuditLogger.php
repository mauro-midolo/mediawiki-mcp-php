<?php

declare(strict_types=1);

namespace MediaWikiMcp\Logging;

use MediaWikiMcp\Core\Json;
use MediaWikiMcp\Core\Storage;
use MediaWikiMcp\Security\Redactor;

/**
 * Optional JSON-lines audit log. Disabled by default.
 *
 * Arguments pass through Redactor: passwords, tokens, tickets and page text
 * are never written. Client IPs are hashed unless audit.hash_ip is false.
 */
final class AuditLogger
{
    public function __construct(
        private readonly bool $enabled,
        private readonly string $path,
        private readonly ?Storage $storage,
        private readonly bool $hashIp,
        private readonly string $salt,
    ) {
    }

    /** @param array<string, mixed> $fields */
    public function log(string $event, array $fields): void
    {
        if (!$this->enabled) {
            return;
        }
        $file = $this->path;
        if ($file === '') {
            $dir = $this->storage?->dir('logs');
            if ($dir === null) {
                ErrorLogger::log('Audit log directory unavailable');
                return;
            }
            $file = $dir . '/audit-' . gmdate('Y-m') . '.log';
        }
        if (isset($fields['ip']) && is_string($fields['ip']) && $this->hashIp) {
            $fields['ip'] = substr(hash_hmac('sha256', $fields['ip'], $this->salt), 0, 16);
        }
        $line = Json::encode(['time' => gmdate('c'), 'event' => $event] + Redactor::redact($fields)) . "\n";
        if (@file_put_contents($file, $line, FILE_APPEND | LOCK_EX) === false) {
            ErrorLogger::log('Audit log not writable');
        } else {
            @chmod($file, 0600);
        }
    }
}
