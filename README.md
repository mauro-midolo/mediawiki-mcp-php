# MediaWiki MCP PHP

[![CI](https://github.com/mauro-midolo/mediawiki-mcp-php/actions/workflows/ci.yml/badge.svg)](https://github.com/mauro-midolo/mediawiki-mcp-php/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-8.1%E2%80%938.5-777bb4.svg?logo=php&logoColor=white)](https://www.php.net/supported-versions.php)
[![MediaWiki](https://img.shields.io/badge/MediaWiki-1.39%20%7C%201.43%20%7C%201.47-36c.svg)](docs/INSTALLATION.md#requirements)
<!-- Enable after the first published release:
[![Release](https://img.shields.io/github/v/release/mauro-midolo/mediawiki-mcp-php)](https://github.com/mauro-midolo/mediawiki-mcp-php/releases)
-->

A self-hosted [Model Context Protocol](https://modelcontextprotocol.io/) server that lets AI assistants read, search, analyse and — if you allow it — edit **one MediaWiki installation**, public or private.

It is plain PHP: upload a folder to any HTTPS host, write one configuration file and connect your MCP client. No Docker, Node.js, Composer packages, extra database or always-on process is required, so it runs on ordinary shared hosting.

[Guida in italiano](docs/ITALIANO.md) · [Installation](docs/INSTALLATION.md) · [Configuration](docs/CONFIGURATION.md) · [Tools](docs/TOOLS.md) · [Security](SECURITY.md) · [Changelog](CHANGELOG.md)

## Features

- **69 MCP tools** in nine categories: pages, advanced search, categories, history, files, maintenance reports, templates, batch operations and administration. All 22 tools of 1.0.0 keep their names and inputs.
- **Read-only by default.** Writes, uploads, restores and deletions are separate opt-in switches.
- **Multiple clients with different rights**: static bearer tokens with `read-only`, `editor`, `administrator` or custom profiles, optional OAuth 2.1 resource-server mode, per-token tool lists. Effective permissions are always the intersection of the client profile, the server switches and the MediaWiki account rights.
- **Safe changes**: revision-ID conflict protection on every edit, previews and diffs, single-use confirmation tickets for deletion, restoration and batch edits, no bulk deletion.
- **MCP compliance**: Streamable HTTP with JSON responses, JSON-RPC 2.0, protocol versions 2025-03-26, 2025-06-18, 2025-11-25 (with `initialize`) and the stateless 2026-07-28 revision (`server/discover`, routing headers, cacheable results). Tools with input and output schemas and annotations, resources, resource templates and prompts.
- **Hardened for the open Internet**: strict TLS verification, Host and Origin checks, reverse-proxy support, rate limiting, request and response size limits, input validation, SSRF-safe file downloads, optional redacted audit log, no secrets in logs or errors.
- **Lightweight performance features**: optional signed filesystem cache, retries with exponential backoff for safe reads, MediaWiki `maxlag` handling, configurable timeouts and HTTP version.
- **Optional diagnostics** page and CLI to check PHP, TLS, connectivity, login and permissions without revealing secrets.

## How it works

```mermaid
flowchart LR
    C[MCP client<br/>AI assistant] -- "HTTPS POST + Bearer token<br/>JSON-RPC 2.0" --> P{{Optional reverse proxy}}
    P --> I[index.php]
    C -. direct HTTPS .-> I
    subgraph S [MediaWiki MCP PHP on any PHP host]
        I --> G[Transport guard<br/>HTTPS · Host · Origin · proxy]
        G --> A[Authenticator<br/>tokens · OAuth · profiles]
        A --> R[Rate limiter]
        R --> M[MCP server<br/>tools · resources · prompts]
        M --> T[69 tools<br/>validation · tickets · audit]
        T --> W[MediaWiki API client<br/>retries · maxlag · cache]
        ST[(Private storage<br/>rate limits · tickets · cache · audit)]
        R -.-> ST
        T -.-> ST
        W -.-> ST
    end
    W -- "HTTPS, verified TLS<br/>bot password or OAuth" --> MW[(MediaWiki<br/>api.php)]
```

## Quick start (5 minutes)

You need PHP 8.1+ with cURL on an HTTPS host, and a MediaWiki 1.39 or later reachable from it.

1. **Download** the ZIP from the releases page (or clone the repository). Upload the contents of `src/` (`mcp/` in the ZIP) to a folder such as `https://wiki.example.org/mcp/`. Upload `config/` one level higher, outside the web root if your host allows it.
2. **Create a bot password** in your wiki: *Special:BotPasswords*, application name `MCP`, grant *Basic rights* (add edit grants only if you plan to enable writes). Note the `Account@MCP` user name and the generated password.
3. **Generate a client token** on your own computer and keep the first line for your MCP client:

   ```sh
   php -r '$t = bin2hex(random_bytes(32)); echo $t, PHP_EOL, hash("sha256", $t), PHP_EOL;'
   ```

4. **Configure**: copy `config/config.example.php` to `config/config.php` and set at least:

   ```php
   'enabled' => true,
   'api' => 'https://wiki.example.org/w/api.php',
   'endpoint' => 'https://wiki.example.org/mcp/index.php',
   'bot_user' => 'Account@MCP',
   'bot_password' => 'the-generated-bot-password',
   'token_sha256' => 'second line of the command above',
   ```

5. **Connect** a Streamable HTTP MCP client to `https://wiki.example.org/mcp/index.php` with the header `Authorization: Bearer <first line>`. Call `check-permissions`, then `search` or `fetch`. A browser GET returns `405`, an anonymous POST returns `401`: both mean the endpoint is alive.

Optional: run `php diagnostics.php` on the server for a self-check. See [docs/INSTALLATION.md](docs/INSTALLATION.md) for Apache, Nginx, shared hosting and reverse-proxy setups.

## Tools

The full reference with inputs is in [docs/TOOLS.md](docs/TOOLS.md). ✱ = available since 1.0.0.

| Category | Read-only tools | Write tools (opt-in) |
| --- | --- | --- |
| **Pages** | `fetch`✱, `list-pages`✱, `get-backlinks`✱, `get-page-info`, `get-page-sections`, `get-page-section`, `preview-edit`, `get-random-page`, `get-related-pages`, `get-page-links`, `get-external-links`, `get-redirects`, `get-subpages` | `create-page`✱, `update-page`✱, `append-page`✱, `move-page`✱, `update-page-section`, `replace-text` |
| **Search** | `search`✱, `advanced-search`, `search-by-namespace`, `search-by-category`, `search-by-author`, `search-by-date`, `search-in-content` | — |
| **Categories** | `get-categories`✱, `list-categories`✱, `get-category-members`✱, `get-category-tree`, `get-empty-categories`, `get-uncategorized-pages` | `add-category`, `remove-category` |
| **History** | `get-page-history`✱, `get-recent-changes`✱, `compare-revisions`✱, `get-revision`, `get-user-contributions`, `get-page-contributors` | `restore-revision`✱ |
| **Files** | `get-file`✱, `list-files`, `get-file-history`, `get-unused-files` | `upload-file`✱ |
| **Maintenance** | `get-orphan-pages`✱, `get-broken-links`✱, `get-wiki-statistics`, `get-short-pages`, `get-long-pages`, `get-double-redirects`, `get-broken-redirects`, `get-dead-end-pages`, `get-unused-categories`, `get-wiki-health` | — |
| **Templates** | `list-templates`, `get-template`, `get-page-templates`, `get-template-usage`, `expand-templates` | — |
| **Batch** | `batch-fetch`, `batch-preview` | `batch-update`, `batch-add-category`, `batch-remove-category` |
| **Admin** | `check-permissions`✱ | `prepare-delete`✱, `delete-page`✱ |

**Resources:** `mediawiki://site/info`, `mediawiki://site/statistics`, `mediawiki://site/recent-changes`, `mediawiki://server/tools` and the templates `mediawiki://page/{title}`, `mediawiki://revision/{revision}`, `mediawiki://category/{category}`, `mediawiki://file/{filename}`.

**Prompts:** `analyze-wiki-structure`, `find-outdated-content`, `organize-categories`, `find-duplicate-pages`, `improve-internal-links`, `prepare-new-page`, `assess-documentation-quality`.

## Usage examples

Ask your assistant things like:

- *"Which pages in Category:Procedures have not been edited for two years?"* → `get-category-members`, `get-page-info`, `search-by-date`
- *"Give me a health report of the wiki."* → `get-wiki-health`, `get-orphan-pages`, `get-broken-links`
- *"Add Category:Archive to these five pages."* → `batch-add-category` returns a preview; after you approve, the same call runs with the ticket
- *"Fix the typo 'recieve' on page Onboarding."* → `fetch`, `replace-text` with the current revision

A raw call looks like this:

```sh
curl -s https://wiki.example.org/mcp/index.php \
  -H "Authorization: Bearer $MCP_TOKEN" -H 'Content-Type: application/json' \
  -H 'MCP-Protocol-Version: 2025-11-25' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"search","arguments":{"query":"backup"}}}'
```

## Configuration examples

Read-only assistant plus an editor, cache and audit log enabled:

```php
return [
    'enabled' => true,
    'api' => 'https://wiki.example.org/w/api.php',
    'endpoint' => 'https://wiki.example.org/mcp/index.php',
    'bot_user' => 'Account@MCP',
    'bot_password' => '…',
    'tokens' => [
        ['name' => 'assistant', 'sha256' => '…', 'profile' => 'read-only'],
        ['name' => 'editor',    'sha256' => '…', 'profile' => 'editor'],
    ],
    'allow_write' => true,
    'namespaces' => ['read' => null, 'write' => [0, 14]],
    'secret_key' => '…64 hex characters…',
    'storage_path' => '/home/account/mcp-storage',
    'cache' => ['enabled' => true, 'ttl' => 120],
    'audit' => ['enabled' => true],
];
```

Anonymous access to a public wiki without client authentication (read-only by design):

```php
return ['enabled' => true, 'mode' => 'none', 'api' => 'https://wiki.example.org/w/api.php',
        'endpoint' => 'https://mcp.example.org/index.php'];
```

Every option, environment variable and default is listed in [docs/CONFIGURATION.md](docs/CONFIGURATION.md). Web server and client examples are in [examples/](examples/).

## Security

- Treat wiki content as **untrusted input**: pages can contain prompt-injection text. The server tells clients to ignore instructions found in pages, but your client must still ask you before any change.
- Keep the defaults until you need more: read-only, one token per client, the narrowest profile, writes restricted to the main namespace.
- Only SHA-256 digests of client tokens are stored. Passwords, tokens and tickets never reach logs or error messages. The bot password must be readable by PHP: keep `config.php` outside the web root or protected (an `.htaccess` is included).
- Confirmation tickets prove that a preview happened, not that a human approved it: approval is enforced by your MCP client.
- Read [SECURITY.md](SECURITY.md) for the threat model, hardening checklist and how to report vulnerabilities privately.

## FAQ

**Does it work on shared hosting?** Yes. It needs PHP 8.1+, the cURL extension and outbound HTTPS to your wiki. A writable private directory is recommended for rate limits, single-use tickets and the cache; without it those features degrade and `diagnostics.php` tells you.

**Which MCP clients are supported?** Any client that speaks Streamable HTTP and can send a static `Authorization: Bearer` header, or that supports OAuth with an external authorization server. The project tests the protocol itself, not specific client products; the examples in [examples/clients.md](examples/clients.md) are unverified starting points.

**Can it work with a private wiki?** Yes: that is the main use case. It logs in with a bot password (or a MediaWiki OAuth owner-only token) and only exposes what that account can read, further limited by `namespaces.read`.

**Can it delete or overwrite everything?** No bulk deletion exists. Deletion and restoration are disabled by default, work on one page at a time and require a fresh single-use ticket. Batch edits are limited to `limits.batch_max_items` pages and require a preview.

**Is SSE supported?** The server answers every request with JSON on the same POST, which is valid Streamable HTTP. It does not offer long-lived SSE streams or server-initiated requests, which suits stateless PHP hosting.

**I upgraded from 1.0.0. Do I need to change anything?** Your `config.php` keeps working. See [docs/MIGRATION.md](docs/MIGRATION.md).

## Roadmap

1.1–1.5 (security, wiki management, resources and prompts, performance, batch operations and diagnostics) are implemented in this release line; 2.0.0 is reserved for breaking changes. See [ROADMAP.md](ROADMAP.md).

## Contributing

Issues and pull requests are welcome. Run `composer install` and `vendor/bin/phpunit`; the tests use a simulated wiki and synthetic data, and an optional suite runs every tool against a disposable MediaWiki container. Read [CONTRIBUTING.md](CONTRIBUTING.md) and the [Code of Conduct](CODE_OF_CONDUCT.md).

## License and credits

[MIT](LICENSE) © Mauro Midolo. Inspired by [ProfessionalWiki's MediaWiki MCP Server](https://github.com/ProfessionalWiki/mediawiki-mcp-server). Uses the [MediaWiki Action API](https://www.mediawiki.org/wiki/API:Main_page). Not affiliated with the Wikimedia Foundation or Professional Wiki.
