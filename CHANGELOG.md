# Changelog

All notable changes are documented here. The project follows [Semantic Versioning](https://semver.org/). The 1.1–1.5 milestones of the [roadmap](ROADMAP.md) were developed together and are released as **1.5.0**; they are listed by milestone for readability. Nothing here breaks 1.0.0 configurations or tool calls; see [docs/MIGRATION.md](docs/MIGRATION.md) for behaviour details.

## [1.5.0] – Unreleased

### 1.1 – Security and stability

- Modular PSR-4 code base under `src/` without runtime Composer dependencies; installation is still a file upload.
- Configuration: extended format with environment variable overrides, validation that lists every problem without echoing secrets, `config/` directory outside the web root (1.0.0 locations still work).
- Multiple bearer tokens with `read-only`, `editor`, `administrator` and custom profiles, per-token tool allowlists.
- Effective permissions are the intersection of the client profile, the `allow_*` switches and the MediaWiki account rights, checked before every write.
- OAuth resource server: multiple pinned keys, scope-to-profile mapping, `insufficient_scope` step-up challenges, `hybrid` mode; `typ` validation.
- MediaWiki OAuth 2 owner-only access tokens as an alternative to bot passwords; anonymous read-only access to public wikis (`mode: none`).
- Trusted-proxy mode with IPv4/IPv6 CIDR lists and spoof-resistant client IP detection, Origin allowlist with CORS, extra allowed hosts.
- Rate limiting per client, per client for writes and per IP for failed authentications.
- Strict JSON Schema validation (types, lengths in code points, patterns, enums, nested objects); titles reject characters MediaWiki forbids.
- Confirmation tickets are now single-use and bound to the client; signing keys come from `secret_key` instead of the bot password.
- Optional audit log with redaction of passwords, tokens, tickets and page text; error log scrubbing.
- Security headers (CSP, X-Frame-Options, Referrer-Policy) and `.htaccess` files that expose only the entry points.
- Write tools send `baserevid` (and `basetimestamp` when known); text computed by the server (`replace-text`, category and batch edits) is sent with an MD5 integrity check.

### 1.2 – Advanced wiki management

- Pages: `get-page-info`, `get-page-sections`, `get-page-section`, `update-page-section`, `replace-text`, `preview-edit`, `get-random-page`, `get-related-pages`, `get-page-links`, `get-external-links`, `get-redirects`, `get-subpages`.
- Search: `advanced-search`, `search-by-namespace`, `search-by-category`, `search-by-author`, `search-by-date`, `search-in-content` (CirrusSearch features detected and reported when missing).
- Categories: `get-category-tree`, `add-category`, `remove-category`, `get-empty-categories`, `get-uncategorized-pages`; localised category namespaces and aliases are recognised.
- History: `get-revision`, `get-user-contributions`, `get-page-contributors`; `get-recent-changes` gains optional filters and pagination.
- Files: `list-files`, `get-file-history`, `get-unused-files`; configurable upload and download sizes and types (PNG, JPEG, PDF by default; GIF and WebP optional; never SVG).
- Maintenance: `get-wiki-statistics`, `get-short-pages`, `get-long-pages`, `get-double-redirects`, `get-broken-redirects`, `get-dead-end-pages`, `get-unused-categories`, `get-wiki-health`.
- Templates: `list-templates`, `get-template` (with TemplateData), `get-page-templates`, `get-template-usage`, `expand-templates`.
- Namespace policies for reads and writes; tools can be enabled or disabled individually.

### 1.3 – MCP resources and prompts

- MCP protocol 2026-07-28 alongside 2025-03-26, 2025-06-18 and 2025-11-25 on the same endpoint: `server/discover`, `_meta` version negotiation, `Mcp-Method`/`Mcp-Name` validation, `resultType`, `ttlMs`/`cacheScope`, new error codes.
- Tool titles, output schemas and complete annotations (`readOnlyHint`, `destructiveHint`, `idempotentHint`, `openWorldHint`).
- Invalid tool arguments are reported as tool errors (`isError`), per MCP 2025-11-25.
- Resources, resource templates and seven prompts for structure analysis, outdated content, categories, duplicates, internal links, new pages and documentation quality.
- Optional `tools/list` pagination, JSON-RPC batch support for 2025-03-26 clients, HTTP status codes aligned with the transport specification.

### 1.4 – Performance and caching

- Optional HMAC-signed filesystem cache isolated per client, invalidated after every write.
- Retries with exponential backoff and jitter for safe reads (timeouts, HTTP 429/5xx), MediaWiki `maxlag` handling with `Retry-After`; writes are never retried after ambiguous failures.
- One login per HTTP request shared by all calls; site information cached separately.
- Configurable timeouts, HTTP version (1.1 by default), private CA bundle, `CONNECT_TO` routing, response and output size limits.

### 1.5 – Batch operations and diagnostics

- `batch-fetch`, `batch-preview`, `batch-update`, `batch-add-category`, `batch-remove-category` with configurable limits, diffs, single-use tickets bound to the exact changes and per-page results. No bulk deletion.
- `diagnostics.php` (CLI and protected HTTP, disabled by default) checking PHP, extensions, configuration, storage, HTTPS, certificate expiry, MediaWiki version, login and rights.

### Tooling

- PHPUnit suite (unit, integration with a simulated wiki, end-to-end HTTP, TLS) replacing the Python test; optional live suite verified against MediaWiki 1.39, 1.43 and 1.47.
- GitHub Actions: syntax check, tests on PHP 8.1–8.5, PHPStan, PSR-12, dependency validation and audit, secret scanning, live MediaWiki tests, package dry run and draft releases with a ZIP on version tags.
- Documentation rewritten: installation, configuration, authentication, tools, proxy, troubleshooting, architecture, migration, Italian guide; contribution, security, roadmap and code of conduct.

## [1.0.0]

First public edition. Configurable API, public endpoint, bot identity and optional authenticated reverse proxy. Includes 14 read tools and eight optional operations, signed previews, local tests and English and Italian installation guides.
