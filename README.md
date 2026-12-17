# MediaWiki MCP PHP

A self-hosted MCP server for one MediaWiki installation. Search private pages, compare revisions, find broken links and optionally edit content from an MCP client. The server runs as a PHP endpoint on a conventional HTTPS host. No Composer packages, Node.js process or separate database are required.

[Guida in italiano](docs/ITALIANO.md) · [Tool reference](docs/TOOLS.md) · [Security](SECURITY.md) · [MIT](LICENSE)

## Quick start

1. Use PHP 8.1+ with cURL and a current CA bundle. Use a supported PHP release for production. The wiki must expose the MediaWiki Action API and bot passwords. The original deployment was tested on MediaWiki 1.47.1 with PHP 8.4.
2. Create a dedicated account with the minimum required rights. In Special:BotPasswords create an application named MCP with basic access. Keep the generated username and password private.
3. Upload only the contents of `src/` to a directory such as `/mcp/`. Keep the tests and repository metadata off your web server. Configure HTTPS and protect the private files as described in [Security](SECURITY.md).
4. Copy `config.example.php` to `config.php`. Set `api` to the final HTTPS URL of api.php, `endpoint` to the exact public MCP URL, and `bot_user` and `bot_password` to the bot credentials. Match the capitalization of the canonical account name.
5. Run the following in a private local terminal. Keep the first line in your client credential store and copy only the second line into `token_sha256`.

```sh
php -r '$t = bin2hex(random_bytes(32)); echo $t, PHP_EOL, hash("sha256", $t), PHP_EOL;'
```

6. Keep the write flags disabled for your first test. Set `enabled` to true. Connect a server-side Streamable HTTP client at `https://wiki.example.org/mcp/index.php` with an Authorization Bearer header. Start with `check-permissions`, then `list-pages` and `fetch`. A GET in a browser returns 405. A valid anonymous POST returns 401 when the transport is configured.
7. For a TLS-terminating reverse proxy follow [the proxy setup](docs/PROXY.md) before enabling the endpoint. Direct mode checks the HTTPS server variable and the configured host. The server rejects requests containing an Origin header.

## Capabilities

The default configuration exposes 14 read tools. Enable up to 22 tools using independent flags for writes, uploads, restoration and deletion. One installation uses one bot identity. All clients with its token share its enabled permissions.

Transport is stateless JSON-RPC over HTTPS POST. It supports MCP versions 2025-03-26, 2025-06-18 and 2025-11-25. Clients requiring persistent SSE, browser CORS, or automatic OAuth client registration need a different setup. Each tool call creates its own MediaWiki session. Check outbound HTTPS access and rate limits on shared hosting.

## Testing

Run these commands from the repository root with PHP, Python 3.9+ and OpenSSL CLI available. Tests use synthetic users, ephemeral keys and loopback services. No live wiki credentials are required.

```sh
python3 tests/test.py
php tests/oauth.php
```

The test suite covers the proxy checks, bearer validation, tool operations, stale revisions and signed confirmations. OAuth tests exercise signed tokens with local keys. Validate your own provider and MCP client before deployment.

## Background

This independent PHP implementation was inspired by [ProfessionalWiki’s MediaWiki MCP Server](https://github.com/ProfessionalWiki/mediawiki-mcp-server). It uses the [MediaWiki Action API](https://www.mediawiki.org/wiki/API:Main_page). It is not affiliated with Wikimedia or Professional Wiki.
