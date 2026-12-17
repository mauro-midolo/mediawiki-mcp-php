<?php

declare(strict_types=1);

namespace MediaWikiMcp\Security;

/** Removes secrets and bulky content before anything is written to a log. */
final class Redactor
{
    private const SECRET = '/pass(word)?|token|secret|authorization|cookie|ticket|key|credential|sig(nature)?$/i';
    private const BULKY = ['text', 'base64', 'content', 'replace', 'search', 'summary'];

    /** @param array<mixed> $data */
    public static function redact(array $data, int $depth = 0): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            if (is_string($k) && preg_match(self::SECRET, $k)) {
                $out[$k] = '[redacted]';
            } elseif (is_string($k) && in_array($k, self::BULKY, true) && is_string($v)) {
                $out[$k] = '[' . strlen($v) . ' bytes]';
            } elseif (is_array($v)) {
                $out[$k] = $depth > 4 ? '[nested]' : self::redact($v, $depth + 1);
            } elseif (is_string($v)) {
                $out[$k] = self::scrub(mb_substr($v, 0, 300));
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /** Masks bearer tokens and long hex/base64 runs that look like credentials. */
    public static function scrub(string $s): string
    {
        $s = preg_replace('/Bearer\s+\S+/i', 'Bearer [redacted]', $s) ?? '';
        return preg_replace('/\b[A-Za-z0-9_\-]{40,}\b/', '[redacted]', $s) ?? '';
    }
}
