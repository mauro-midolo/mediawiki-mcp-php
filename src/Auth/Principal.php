<?php

declare(strict_types=1);

namespace MediaWikiMcp\Auth;

/** The authenticated MCP client for the current request. */
final class Principal
{
    /**
     * @param list<string> $permissions Effective MCP permissions (already capped by the server).
     * @param list<string>|null $tools Optional per-principal tool allowlist.
     * @param list<string> $scopes OAuth scopes, empty for static tokens.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $kind,
        public readonly string $profile,
        public readonly array $permissions,
        public readonly ?array $tools = null,
        public readonly array $scopes = [],
    ) {
    }

    public function can(string $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }

    public function allowsTool(string $tool): bool
    {
        return $this->tools === null || in_array($tool, $this->tools, true);
    }

    /** Stable identifier used for rate limits, tickets and cache isolation. Contains no secret. */
    public function id(): string
    {
        return $this->kind . ':' . $this->name;
    }

    /** Fingerprint of everything that changes what this principal may see. */
    public function scopeKey(): string
    {
        $p = $this->permissions;
        sort($p);
        return hash('sha256', $this->id() . '|' . implode(',', $p) . '|' . implode(',', $this->tools ?? ['*']));
    }
}
