<?php

/*
 * MediaWiki MCP - configuration example.
 *
 * Copy to config/config.php (recommended, ideally outside the web root) or to
 * config.php next to index.php (1.0.0 layout). Keep the copy private.
 * Every key is optional except the ones in the "Required" block.
 * Environment variables named MEDIAWIKI_MCP_* override these values
 * (see docs/CONFIGURATION.md).
 */

return [
    // ---- Required -------------------------------------------------------
    'enabled' => false,
    // Final HTTPS URL of api.php (no redirects are followed).
    'api' => 'https://wiki.example.org/w/api.php',
    // Exact public URL of this MCP endpoint; used for Host checks and OAuth audience.
    'endpoint' => 'https://wiki.example.org/mcp/index.php',

    // ---- Wiki identity --------------------------------------------------
    // Special:BotPasswords credentials ("Account@Application"). Leave both empty
    // for anonymous, read-only access to a public wiki.
    'bot_user' => 'ExampleBot@MCP',
    'bot_password' => '',
    // Alternative to bot passwords: a MediaWiki OAuth 2 owner-only access token.
    'wiki_oauth_token' => '',

    // ---- Client authentication ----------------------------------------
    // bearer: static tokens | oauth: signed JWT access tokens | hybrid: both
    // none: no client authentication, only for anonymous access to a public wiki.
    'mode' => 'bearer',

    // 1.0.0 single token: SHA-256 hex digest of the client token. It gets the
    // "administrator" profile, capped by the allow_* switches below.
    'token_sha256' => '',

    // Multiple tokens with different profiles (store digests only).
    'tokens' => [
        // ['name' => 'assistant', 'sha256' => '<64 hex>', 'profile' => 'read-only'],
        // ['name' => 'editor',    'sha256' => '<64 hex>', 'profile' => 'editor'],
        // ['name' => 'limited',   'sha256' => '<64 hex>', 'profile' => 'read-only', 'tools' => ['search', 'fetch']],
    ],

    // Profiles map to MCP permissions: read, edit, move, upload, restore, delete.
    // Built in: read-only, editor (read, edit, move, upload), administrator (all).
    'profiles' => [
        // 'reviewer' => ['read', 'edit'],
    ],

    // Server-wide ceiling. Effective permissions = profile ∩ these switches ∩
    // rights of the MediaWiki account.
    'allow_write' => false,     // edit and move tools
    'allow_restore' => false,   // restore-revision (also needs allow_write)
    'allow_upload' => false,    // upload-file
    'allow_delete' => false,    // prepare-delete / delete-page

    // Optional OAuth 2.1 resource server (mode oauth or hybrid). Put the pinned
    // public key(s) of the authorization server in config/issuer.pem.
    'oauth' => [
        'issuer' => '',             // exact issuer, e.g. https://auth.example.org/
        'client_ids' => [],         // allowed azp/client_id values
        'subjects' => [],           // allowed sub values, or ['*']
        'scope_profiles' => ['wiki:read' => 'read-only'], // e.g. 'wiki:write' => 'editor'
    ],

    // ---- Reverse proxy and request origin ------------------------------
    'proxy' => [
        // none | managed_key (X-MCP-Proxy-Key, see docs/PROXY.md) | trusted_proxies
        'mode' => 'none',
        'origin_host' => '',        // Host header seen by PHP behind the proxy
        'trusted_proxies' => [],    // e.g. ['127.0.0.1', '10.0.0.0/8'] for trusted_proxies
    ],
    'allowed_hosts' => [],          // extra Host values accepted in direct mode
    'allowed_origins' => [],        // browser origins allowed (CORS); empty = reject any Origin

    // ---- Content policy -------------------------------------------------
    'namespaces' => [
        'read' => null,             // null = all, or e.g. [0, 6, 10, 14]
        'write' => [0],             // namespaces where edit tools may write
    ],
    'tools' => [
        'enabled' => null,          // null = all, or an allowlist of tool names
        'disabled' => [],           // e.g. ['get-wiki-health', 'upload-file']
    ],

    // ---- Limits ---------------------------------------------------------
    'limits' => [
        'max_request_bytes' => 1048576,
        'max_response_bytes' => 2097152,   // per MediaWiki response
        'max_output_bytes' => 1048576,     // per tool result
        'max_list_limit' => 50,
        'chunk_chars' => 12000,
        'max_text_chars' => 120000,
        'max_upload_bytes' => 524288,
        'max_download_bytes' => 524288,
        'upload_types' => ['png', 'jpeg', 'pdf'], // also gif, webp; SVG is never allowed
        'batch_max_items' => 10,
        'batch_fetch_max_items' => 20,
    ],
    'rate_limit' => [
        'enabled' => true,
        'requests_per_minute' => 120,       // per client
        'writes_per_minute' => 20,          // per client; batch items count individually
        'auth_failures_per_minute' => 20,   // per IP address
    ],
    'ticket_ttl' => 300,                    // confirmation ticket lifetime (seconds)

    // ---- Outbound HTTP ----------------------------------------------------
    'http' => [
        'connect_timeout' => 4,
        'timeout' => 12,
        'http_version' => '1.1',            // 1.1 (most compatible), 2 or auto
        'ca_file' => '',                    // extra CA bundle for a private CA
        'connect_to' => [],                 // e.g. ['wiki.example.org:443:127.0.0.1:443']
    ],
    'retry' => ['max_attempts' => 3, 'base_delay_ms' => 400, 'max_delay_ms' => 4000],
    'maxlag' => 5,                          // seconds; 0 disables the maxlag parameter

    // ---- Storage, cache and logs -------------------------------------
    // Private writable directory (rate limits, tickets, cache, audit log).
    // Default: a per-installation folder in the system temp directory.
    'storage_path' => '',
    // Random 64+ hex characters used to sign cursors, tickets and cache entries.
    // Generate with: php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
    'secret_key' => '',
    'cache' => ['enabled' => false, 'ttl' => 60, 'siteinfo_ttl' => 3600],
    'audit' => ['enabled' => false, 'path' => '', 'hash_ip' => true, 'log_reads' => false],

    // ---- Diagnostics (diagnostics.php) -------------------------------
    'diagnostics' => ['enabled' => false, 'token_sha256' => ''],

    // Path on the API origin where get-file may download bytes from.
    'images_path' => '/images/',
];
