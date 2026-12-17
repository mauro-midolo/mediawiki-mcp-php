<?php

declare(strict_types=1);

namespace MediaWikiMcp\Core;

/**
 * Private working directory for cache entries, rate-limit counters,
 * single-use ticket markers and the optional audit log.
 *
 * File names are always derived from hashes, never from user input, which
 * rules out path traversal. Directories are created with mode 0700 and get a
 * deny-all .htaccess in case they end up below the web root.
 */
final class Storage
{
    private ?bool $usable = null;

    public function __construct(private readonly string $root)
    {
    }

    public function root(): string
    {
        return $this->root;
    }

    public function isUsable(): bool
    {
        if ($this->usable === null) {
            $this->usable = $this->ensureDir($this->root);
        }
        return $this->usable;
    }

    /** Returns the absolute directory for a fixed area name, creating it when needed. */
    public function dir(string $area): ?string
    {
        if (!preg_match('/^[a-z0-9-]+$/D', $area) || !$this->isUsable()) {
            return null;
        }
        $dir = $this->root . '/' . $area;
        return $this->ensureDir($dir) ? $dir : null;
    }

    public function writeAtomic(string $file, string $data): bool
    {
        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, $data, LOCK_EX) === false) {
            return false;
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    /**
     * Runs $fn with an exclusive lock on $file and its current contents; $fn returns the new contents.
     *
     * @param callable(string): array{0: string, 1: mixed} $fn
     */
    public function locked(string $file, callable $fn): mixed
    {
        $h = @fopen($file, 'c+');
        if ($h === false) {
            throw new \RuntimeException('Storage unavailable');
        }
        try {
            if (!flock($h, LOCK_EX)) {
                throw new \RuntimeException('Storage lock failed');
            }
            $current = stream_get_contents($h);
            [$next, $result] = $fn($current === false ? '' : $current);
            ftruncate($h, 0);
            rewind($h);
            fwrite($h, $next);
            fflush($h);
            flock($h, LOCK_UN);
            return $result;
        } finally {
            fclose($h);
            @chmod($file, 0600);
        }
    }

    /**
     * Server secret used when secret_key is not configured: generated once and kept in storage.
     */
    public function generatedSecret(): ?string
    {
        if (!$this->isUsable()) {
            return null;
        }
        $file = $this->root . '/secret.key';
        $existing = @file_get_contents($file);
        if (is_string($existing) && preg_match('/^[0-9a-f]{64}$/D', trim($existing))) {
            return trim($existing);
        }
        $key = bin2hex(random_bytes(32));
        $h = @fopen($file, 'x');
        if ($h === false) {
            $again = @file_get_contents($file);
            return is_string($again) && preg_match('/^[0-9a-f]{64}$/D', trim($again)) ? trim($again) : null;
        }
        fwrite($h, $key);
        fclose($h);
        @chmod($file, 0600);
        return $key;
    }

    /** Deletes files older than $maxAge seconds in an area; called opportunistically. */
    public function prune(string $area, int $maxAge, int $budget = 200): void
    {
        $dir = $this->dir($area);
        if ($dir === null) {
            return;
        }
        $limit = time() - $maxAge;
        foreach (new \DirectoryIterator($dir) as $f) {
            if ($budget-- <= 0) {
                break;
            }
            if (
                $f->isFile() && !$f->isDot() && $f->getFilename()[0] !== '.' && $f->getFilename() !== 'index.html'
                && $f->getMTime() < $limit
            ) {
                @unlink($f->getPathname());
            }
        }
    }

    private function ensureDir(string $dir): bool
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return false;
        }
        if (!is_writable($dir)) {
            return false;
        }
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");
        }
        if (!is_file($dir . '/index.html')) {
            @file_put_contents($dir . '/index.html', '');
        }
        return true;
    }
}
