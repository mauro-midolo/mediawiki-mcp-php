# Architecture

The server is a stateless PHP application: every HTTP request builds the objects it needs, talks to MediaWiki and returns one JSON response. Nothing runs between requests. Optional state (rate-limit counters, used tickets, cache, audit log) lives in a private storage directory as small files.

## Layout

```
src/                        deployable folder (upload as mcp/)
├── index.php               HTTP entry point
├── diagnostics.php         optional self-check (CLI or protected HTTP)
├── bootstrap.php           version constant, PSR-4 autoloader, mbstring fallback
├── .htaccess               exposes only the two entry points on Apache
├── Core/                   Application (front controller), HttpRequest/Response, Json, Storage, Diagnostics
├── Config/                 Config (normalisation + validation), ConfigLoader (file + env)
├── Auth/                   Authenticator, JwtValidator, Principal, Permissions
├── Security/               TransportGuard, InputValidator, Signer, Tickets, RateLimiter, Redactor
├── MCP/                    Server (JSON-RPC + version negotiation), ResourceProvider, PromptProvider, errors
├── MediaWiki/              HttpTransport, CurlTransport, ApiClient, ApiException
├── Cache/                  FileCache
├── Logging/                AuditLogger, ErrorLogger
└── Tools/                  ToolDefinition, ToolRegistry, ToolContext, Schema, ToolError
    └── Catalog/            PageTools, SearchTools, CategoryTools, HistoryTools, FileTools,
                            MaintenanceTools, TemplateTools, BatchTools, AdminTools
config/                     config.example.php, .htaccess (private: config.php, issuer.pem, proxy-key.php)
tests/                      Unit, Integration (simulated wiki), Live (real MediaWiki), Support
docs/, examples/, .github/
```

No Composer autoloader is needed at runtime; `composer.json` only declares development tools.

## Request flow

```mermaid
sequenceDiagram
    participant C as MCP client
    participant A as Application
    participant G as TransportGuard
    participant U as Authenticator
    participant L as RateLimiter
    participant S as MCP Server
    participant T as Tool handler
    participant W as ApiClient
    participant M as MediaWiki

    C->>A: POST index.php (JSON-RPC)
    A->>A: load and validate config (503 if invalid)
    A->>G: HTTPS, Host, proxy, Origin
    A->>U: Bearer token / JWT → Principal (profile ∩ switches)
    A->>L: per-IP failures, per-client requests
    A->>S: JSON-RPC message
    S->>S: negotiate version (initialize, header or _meta), routing headers
    S->>T: tools/call → validate input schema, write budget
    T->>W: read/write with revision checks
    W->>M: login (once), queries, edits (retries, maxlag, cache)
    M-->>W: JSON (formatversion=2)
    W-->>T: data or ApiException
    T-->>S: structured result or ToolError
    S-->>C: result {content, structuredContent} or isError
```

## Key design decisions

- **Stateless protocol handling.** `initialize` returns capabilities but creates no session; every request is authenticated and independent. This matches both the 2025 Streamable HTTP transport (sessions are optional) and the stateless 2026-07-28 revision, and suits PHP hosting.
- **One endpoint, two protocol eras.** Requests with `params._meta["io.modelcontextprotocol/protocolVersion"]` follow 2026-07-28 rules (routing headers checked, `resultType`, `ttlMs`/`cacheScope`, `server/discover`); others follow 2025-03-26 to 2025-11-25.
- **Tools as data.** Each tool is a `ToolDefinition` with schemas, permission, annotations and a closure. The registry filters what each principal sees; the server validates arguments against the same schema it publishes.
- **Defence in depth for writes.** Permission ceiling (profile ∩ switch) → namespace policy → revision ID check → MediaWiki rights → `baserevid`/`basetimestamp` → single-use ticket for destructive and multi-page operations.
- **Signed opaque values.** Cursors, tickets and cache entries are HMAC-signed with keys derived per purpose from `secret_key`, so clients and other tenants cannot forge or alter them.
- **Fail closed on security, open on convenience.** Invalid configuration, OAuth problems or untrusted proxies stop the request; an unwritable storage directory disables rate limits and caching with a logged warning, but destructive operations that need single-use tickets refuse to run.
- **Safe retries only.** Reads are retried with exponential backoff; writes only after `maxlag` (MediaWiki guarantees nothing happened). Ambiguous write failures return "Unknown outcome" instead of retrying.

## Extending

To add a tool, register it in the relevant `Catalog/*Tools.php` class:

```php
$this->tool($r, self::CAT, 'get-something', 'Human title', 'Description for the model.',
    ['title' => Schema::title()] + $this->paging($this->max), ['title'],
    $this->something(...), Permissions::READ, ['output' => Schema::listOut()]);
```

Use `ToolContext` helpers (`query`, `paginate`, `page`, `checkReadNamespace`, `checkWriteNamespace`, `requireWikiRights`, `saveText`, `tickets`) so security checks stay consistent, then add integration tests with `MockWiki` and a step in `tests/Live`.
