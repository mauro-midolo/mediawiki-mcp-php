# Migrating from 1.0.0

1.5.0 is backwards compatible: the 22 tools keep their names, inputs and behaviour, and a 1.0.0 `config.php` works unchanged. Changing the folder layout is optional but recommended.

## Steps

1. **Back up** your current `mcp/` folder, including `config.php`, `proxy-key.php` and `issuer.pem`.
2. **Replace the code**: delete the old `index.php`, `operations.php`, `advanced.php` and `auth.php`, then upload the new contents of `src/` (all folders, `index.php`, `diagnostics.php`, `bootstrap.php`, `.htaccess`).
3. **Keep or move your private files.** They are still found next to `index.php`. Recommended: move `config.php`, `proxy-key.php` and `issuer.pem` to a `config/` directory one level above `mcp/` (or point `MEDIAWIKI_MCP_CONFIG` to the file).
4. **Add a private storage directory and a secret key** (optional but recommended):

   ```php
   'storage_path' => '/home/account/mcp-storage',
   'secret_key' => '…64 hex characters…',
   ```

   Without them, a key and data directory are created under the system temp directory.
5. **Run** `php diagnostics.php` and call `check-permissions` from your client.

## What stays the same

| 1.0.0 setting | Behaviour in 1.5.0 |
| --- | --- |
| `token_sha256` | Becomes token `default` with profile `administrator`; tools are still enabled only by the `allow_*` switches. |
| `allow_write`, `allow_upload`, `allow_restore`, `allow_delete` | Same meaning; they are now the server-wide ceiling for every client. |
| `trust_managed_proxy`, `origin_host`, `proxy-key.php` | Mapped to `proxy.mode = managed_key`; same headers and checks. |
| `mode => 'oauth'`, `issuer`, `client_id`, `subject` | Mapped to `oauth.issuer`, `oauth.client_ids`, `oauth.subjects`; `wiki:read` still maps to read-only. |
| `images_path` | Unchanged. |
| Writes only in the main namespace | Default `namespaces.write = [0]`. |
| Origin header rejected | Still the default (`allowed_origins = []`). |

## What changes (non-breaking)

- **Invalid tool arguments** now return a tool result with `isError: true` (as required by MCP 2025-11-25) instead of a JSON-RPC `-32602` error. Unknown tools still return `-32602`.
- **Malformed JSON-RPC** returns HTTP 400 with the JSON-RPC error instead of HTTP 200.
- **Confirmation tickets** keep the 75-character format but are now bound to the client and **single-use**; a ticket from 1.0.0 cannot be reused after upgrading (they expire after 5 minutes anyway).
- **Cursors** issued by 1.0.0 become invalid after the upgrade; restart the listing.
- `tools/list` returns more tools; clients should not assume exactly 14 or 22.
- `get-recent-changes` accepts optional filters and returns `nextCursor`; without arguments it behaves as before.
- Write tools now also verify the MediaWiki account's rights before acting, and every edit sends `baserevid` (and `basetimestamp`) for conflict detection.
- New response headers: `Referrer-Policy`, `X-Frame-Options`, `Content-Security-Policy`.
- Rate limiting is on by default (120 requests/min, 20 writes/min per client, 20 failed logins/min per IP). Disable or tune it with `rate_limit`.

## Rolling back

Restore the backed-up folder. 1.5.0 does not modify the wiki's data model or your configuration file; its storage directory can be deleted.
