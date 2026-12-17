# Installation

## Requirements

| Component | Requirement |
| --- | --- |
| PHP | 8.1, 8.2, 8.3, 8.4 or 8.5 (tested in CI). Use a release that still receives security fixes. |
| PHP extensions | `curl` and `json` (required); `openssl` for OAuth mode; `mbstring` recommended (a fallback is included). |
| Web server | Any server that runs PHP over HTTPS: Apache, Nginx + PHP-FPM, LiteSpeed, IIS, shared hosting. |
| Network | Outbound HTTPS from PHP to the wiki's `api.php`, without redirects. |
| MediaWiki | Action API enabled. Verified against MediaWiki 1.39.17, 1.43.14 and 1.47.1 with every tool. Older versions may work but some tools (previews, sections) need 1.32 or later. |
| Storage (recommended) | A directory writable by PHP, ideally outside the web root, for rate limits, single-use tickets, cache and audit log. |

## 1. Prepare the wiki account

Create a dedicated account (for example `WikiAssistant`) and give it only the groups it needs. Then open **Special:BotPasswords** while logged in as that account:

- Application name: `MCP` → the login name becomes `WikiAssistant@MCP`.
- Grants for read-only use: *Basic rights* (and *High-volume access* for larger lists).
- Additional grants only if you enable the matching switches: *Edit existing pages*, *Create, edit, and move pages*, *Upload new files*, *Delete pages, revisions, and log entries*.
- Optionally restrict *Allowed IP ranges* to your web server's outbound address.

Write down the generated password. Alternatively, register an **owner-only OAuth 2 consumer** (Extension:OAuth) and use its access token as `wiki_oauth_token`. For a **public wiki** you can skip this step and use anonymous read-only access.

## 2. Upload the files

From the release ZIP (or the repository):

```
public_html/            <- web root
├── mcp/                <- contents of src/ (index.php, diagnostics.php, .htaccess, classes)
config/                 <- outside the web root when possible
├── config.php          <- your copy of config.example.php
├── .htaccess
└── issuer.pem / proxy-key.php (only if used)
```

The server looks for the configuration in this order:

1. the file named by the `MEDIAWIKI_MCP_CONFIG` environment variable;
2. `../config/config.php` relative to the `mcp/` folder (as above);
3. `config.php` next to `index.php` (the 1.0.0 layout).

If you can only write inside the web root, put `config/` there too: its `.htaccess` denies HTTP access on Apache, and the PHP file returns an array without printing anything. On Nginx add the deny rules from [examples/nginx.conf.example](../examples/nginx.conf.example).

Do **not** upload `tests/`, `vendor/`, `.github/` or development files.

## 3. Create the configuration

```sh
cp config/config.example.php config/config.php
php -r '$t = bin2hex(random_bytes(32)); echo $t, PHP_EOL, hash("sha256", $t), PHP_EOL;'   # client token
php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'                                          # secret_key
```

Edit `config/config.php`:

```php
'enabled' => true,
'api' => 'https://wiki.example.org/w/api.php',         // final URL, no redirects
'endpoint' => 'https://wiki.example.org/mcp/index.php', // exact public URL of this server
'bot_user' => 'WikiAssistant@MCP',
'bot_password' => '…',
'token_sha256' => '…second line of the first command…',
'secret_key' => '…output of the second command…',
'storage_path' => '/home/account/mcp-storage',          // private, writable
```

Keep the token itself (first line) only in your MCP client's secret storage. On Windows without PHP you can generate both values with Python:

```powershell
python -c "import secrets,hashlib; t=secrets.token_hex(32); print(t); print(hashlib.sha256(t.encode()).hexdigest())"
```

## 4. Check the installation

```sh
php mcp/diagnostics.php            # full check, including HTTPS and login
php mcp/diagnostics.php --offline  # configuration only
```

Then from your computer:

```sh
curl -i -X POST https://wiki.example.org/mcp/index.php                 # expect 401
curl -s https://wiki.example.org/mcp/index.php \
  -H "Authorization: Bearer $MCP_TOKEN" -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"check-permissions","arguments":{}}}'
```

## 5. Connect a client

Use the endpoint URL with the Streamable HTTP transport and the header `Authorization: Bearer <token>`. See [examples/clients.md](../examples/clients.md).

## 6. Enable more (optional)

- Edits: `allow_write => true` and the editor profile for the clients that may write; see [CONFIGURATION.md](CONFIGURATION.md#permissions-and-profiles).
- Uploads, restoration, deletion: `allow_upload`, `allow_restore`, `allow_delete`. Keep tested backups first.
- Several clients: `tokens` with different profiles.
- OAuth: [AUTHENTICATION.md](AUTHENTICATION.md).
- Reverse proxy: [PROXY.md](PROXY.md).

## Server-specific notes

### Apache

The bundled `mcp/.htaccess` blocks every file except `index.php` and `diagnostics.php` and forwards the `Authorization` header. If your host ignores `.htaccess`, use [examples/apache.conf.example](../examples/apache.conf.example). Disable request-body and `Authorization` logging for the endpoint.

### Nginx + PHP-FPM

Nginx ignores `.htaccess`. Use [examples/nginx.conf.example](../examples/nginx.conf.example): it exposes only the two entry points and denies everything else.

### Shared hosting (cPanel, Plesk and similar)

See [examples/shared-hosting.md](../examples/shared-hosting.md). Typical issues: `Authorization` stripped by CGI (fixed by the bundled `.htaccess`), outbound connections blocked by the host (check `diagnostics.php`), old PHP selected for the folder.

### Direct HTTPS on a dedicated host

See [examples/direct-https.md](../examples/direct-https.md).

## Updating

Replace the `mcp/` folder with the new version and keep your `config/` directory. Read [MIGRATION.md](MIGRATION.md) and the [CHANGELOG](../CHANGELOG.md) first.
