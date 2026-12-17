# Troubleshooting

Start with the self-check on the server: `php diagnostics.php` (or `--offline` to skip network checks). It prints no secrets.

## HTTP status codes from the endpoint

| Status | Body | Meaning and fix |
| --- | --- | --- |
| 503 | `Missing configuration` | No `config/config.php`, `config.php` next to `index.php` or `MEDIAWIKI_MCP_CONFIG`. |
| 503 | `Check config.php` | The configuration is invalid or `enabled` is false. The PHP error log and `diagnostics.php` list the exact problems. |
| 503 | `Check OAuth configuration` | OAuth mode without a readable `issuer.pem`, an RSA key of at least 2048 bits, or the OpenSSL extension. |
| 503 | `Missing proxy key hash` | `managed_key` mode without a valid `proxy-key.php`. |
| 503 | `Missing PHP cURL extension.` | Enable `curl` for the PHP version of this folder. |
| 403 | `HTTPS and configured host required` | PHP did not see HTTPS, or the `Host` header differs from `endpoint`. Behind a proxy, configure `proxy.mode` ([PROXY.md](PROXY.md)). |
| 403 | `Untrusted proxy` | Wrong or missing proxy key, wrong `origin_host`, `X-Forwarded-Proto` not exactly `https`, or `REMOTE_ADDR` not in `trusted_proxies`. |
| 403 | `Server-to-server requests only.` / `Origin not allowed` | The request has an `Origin` header (browser). Add the origin to `allowed_origins` if intended. |
| 405 | `Use POST` | Normal for a browser visit. MCP uses POST. |
| 401 | `Token required` | Missing or wrong token. Check that the client sends `Authorization: Bearer …` and that your host forwards the header (see below). |
| 403 + `insufficient_scope` | — | OAuth token valid but without the scope for that tool. |
| 413 / 415 | — | Request too large (`limits.max_request_bytes`) / `Content-Type` is not `application/json`. |
| 429 | `Rate limit exceeded` / `Too many failed authentication attempts` | Wait for `Retry-After` seconds or raise the limits. |
| 400 | JSON-RPC error | Protocol problems: invalid JSON, unsupported `MCP-Protocol-Version` (`-32022` lists supported versions), header mismatch (`-32020`) for 2026-07-28 clients. |

## The Authorization header never reaches PHP

Common with CGI/FastCGI on Apache. The bundled `.htaccess` forwards it; if `.htaccess` is disabled add to the virtual host:

```apache
SetEnvIf Authorization "(.+)" HTTP_AUTHORIZATION=$1
```

For Nginx + PHP-FPM the default `fastcgi_params` pass it; check that no proxy in front removes it.

## Tool errors

| Message | Fix |
| --- | --- |
| `Bot login rejected. Check credentials, cookies and rate limits.` | Wrong bot user or password, IP restriction on the bot password, or MediaWiki login throttling. The user name is `Account@Application`, capitalised as in the wiki. |
| `Unexpected user.` / `Unexpected bot identity.` | The account part of `bot_user` differs from the canonical user name (capitalisation, spaces). |
| `MediaWiki: readapidenied` | The account cannot read through the API (private wiki without the `read` right, or missing grant). |
| `MediaWiki: permissiondenied` / `The wiki account lacks the "edit" right.` | Add the grant to the bot password or the right to the account's group. |
| `Revision changed. Read the page again.` | Someone edited the page after you read it. Fetch it again and redo the change. |
| `… preview expired …` / `ticket already used` | Tickets live 5 minutes and work once. Run the preview step again. |
| `Writes are restricted to the main namespace.` | Add the namespace number to `namespaces.write`. |
| `This namespace is not accessible through this server.` | The page is outside `namespaces.read`. |
| `MediaWiki report disabled.` | The wiki runs in miser mode or disabled that Special page; reports are refreshed by `updateSpecialPages.php`. |
| `… needs the CirrusSearch extension …` | Sorting and `intitle`/`incategory` filters need CirrusSearch. |
| `Previews need MediaWiki 1.32 or later …` | Upgrade MediaWiki; previews use `action=compare` with slots. |
| `cURL error 28 (timeout)` | Slow wiki or blocked outbound traffic. Raise `http.timeout`, check the host's firewall. |
| `TLS verification of the wiki failed.` | Certificate expired, wrong name or private CA. Fix the certificate or set `http.ca_file`. Verification cannot be disabled. |
| `Outbound proxy refused CONNECT.` | The hosting provider blocks outbound HTTPS. Ask them to allow your wiki host. |
| `API HTTP 301/302 …` | `api` points to a URL that redirects (http→https, missing `www`, different path). Use the final URL. |
| `MediaWiki response exceeds the configured size limit.` | Use a smaller `limit`, or raise `limits.max_response_bytes`. |
| `Result too large.` | Request fewer items or another `part`; or raise `limits.max_output_bytes`. |
| `Write rate limit reached.` | Wait a minute or raise `rate_limit.writes_per_minute`. Batch items count individually. |

## Shared hosting specifics

- Choose PHP 8.1+ for the folder in the hosting panel; some panels default to old versions per directory.
- If `storage_path` is not writable, rate limits, tickets and cache are disabled; `diagnostics.php` warns about it. Create a folder in your home directory and set its path.
- Some hosts block `proc_open`, which only affects the test suite, not the server.
- `display_errors` is forced off by `index.php`; look in the hosting error log for `[mediawiki-mcp]` lines.

## Getting help

Open an issue with the bug report template, including the `diagnostics.php` output after checking it contains nothing private. Report security problems privately ([SECURITY.md](../SECURITY.md)).
