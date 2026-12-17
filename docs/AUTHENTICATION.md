# Authentication and authorisation

Two separate identities are involved:

1. **The MCP client → this server**: bearer tokens, OAuth access tokens, or nothing (public wikis).
2. **This server → MediaWiki**: a bot password, a MediaWiki OAuth owner-only token, or anonymous access.

Every client shares the same wiki identity, so the server enforces per-client permissions itself, and the wiki account's own rights are the upper bound.

## Static bearer tokens (`mode: bearer`)

Generate a random token per client and store only its SHA-256 digest:

```sh
php -r '$t = bin2hex(random_bytes(32)); echo $t, PHP_EOL, hash("sha256", $t), PHP_EOL;'
```

```php
'tokens' => [
    ['name' => 'assistant', 'sha256' => '…', 'profile' => 'read-only'],
    ['name' => 'editor',    'sha256' => '…', 'profile' => 'editor'],
    ['name' => 'reports',   'sha256' => '…', 'profile' => 'read-only', 'tools' => ['get-wiki-health', 'get-orphan-pages']],
],
```

- Comparisons are constant-time and every entry is checked.
- Tokens must be sent in the `Authorization: Bearer` header, never in the URL.
- To revoke a client, remove its entry. To rotate, add the new digest, update the client, then remove the old one.
- The 1.0.0 key `token_sha256` still works and maps to a token named `default` with the `administrator` profile, so its rights stay exactly those enabled by the `allow_*` switches.

## OAuth 2.1 resource server (`mode: oauth` or `hybrid`)

The server validates JWT access tokens issued by **your own authorization server** (for example Keycloak, Authentik, Auth0, Entra ID). It never issues tokens, never fetches keys over the network and does not implement dynamic client registration.

```php
'mode' => 'oauth',
'oauth' => [
    'issuer' => 'https://auth.example.org/realms/wiki/',
    'client_ids' => ['mcp-client'],          // accepted azp / client_id
    'subjects' => ['user-123', 'user-456'],  // accepted sub, or ['*']
    'scope_profiles' => [
        'wiki:read' => 'read-only',
        'wiki:write' => 'editor',
        'wiki:admin' => 'administrator',
    ],
],
```

Put the authorization server's public key(s) in `config/issuer.pem` (PEM public keys or certificates; several blocks are allowed for key rotation; RSA 2048+ only).

Token requirements: `alg` RS256 (no `crit` header), `typ` absent, `JWT` or `at+jwt`; `iss` equal to `oauth.issuer`; `aud` containing the exact `endpoint`; `azp` or `client_id` in `client_ids`; `sub` in `subjects`; integer `exp` in the future and `iat` (30 s leeway on `iat`/`nbf`); `scope` mapping to at least one profile. The union of the mapped profiles, capped by the server switches, is the client's permission set.

Discovery:

- Unauthenticated requests get `401` with `WWW-Authenticate: Bearer resource_metadata="<endpoint>?metadata=1", scope="wiki:read"`.
- `GET <endpoint>?metadata=1` returns the RFC 9728 protected resource metadata (`resource`, `authorization_servers`, `scopes_supported`, `bearer_methods_supported`).
- If you can, also serve the same JSON at `/.well-known/oauth-protected-resource/<path>` with a rewrite rule; some clients look there first.
- A valid token lacking the scope for a tool gets `403` with `WWW-Authenticate: Bearer error="insufficient_scope", scope="wiki:write", …` so clients can step up.

`hybrid` accepts static tokens first and OAuth tokens otherwise.

In 1.0.0 OAuth was read-only. That remains the default: only `wiki:read` is mapped until you add more scopes.

## Anonymous access to a public wiki (`mode: none`)

Leave `bot_user`, `bot_password` and `wiki_oauth_token` empty and set `mode` to `none`. Every client is anonymous and read-only; write switches are ignored. All anonymous clients share one request budget (`rate_limit.requests_per_minute`), so keep rate limiting on and consider a reverse proxy with per-IP limits in front of a public endpoint.

## Wiki identity

### Bot passwords (recommended)

Created in Special:BotPasswords. The server logs in once per HTTP request (`action=login` over POST, never in a URL), keeps the session cookies in memory only, verifies that the logged-in user is the expected account and adds `assert=user` to every request. Bot passwords are 32 characters long.

Grant only what you need. Missing grants surface as `MediaWiki: permissiondenied` errors, and `check-permissions` shows the effective rights.

### MediaWiki OAuth 2 owner-only consumer

Register an owner-only consumer with Extension:OAuth and put the access token in `wiki_oauth_token`. It is sent as `Authorization: Bearer` to `api.php`; no login request is made. Use either this or a bot password.

## Permission intersection

```
effective = profile permissions ∩ server switches (allow_*) ∩ MediaWiki account rights
```

- Profiles and switches decide which tools appear in `tools/list`.
- MediaWiki rights are checked when a write tool runs (`edit`, `createpage`, `move`, `upload`, `delete`).
- Namespace policies (`namespaces.read`, `namespaces.write`) apply on top.

## Rate limits and brute force

Failed authentications are counted per client IP; after `rate_limit.auth_failures_per_minute` failures that IP receives 429 until the window resets. Authenticated clients have request and write budgets per minute. Behind a proxy, configure `proxy.mode` so the real client IP is used (see [PROXY.md](PROXY.md)).
