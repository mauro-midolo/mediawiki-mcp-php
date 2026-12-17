# Configuration

The configuration is a PHP file returning an array (`config/config.example.php` documents every key). All keys are optional except `enabled`, `api` and `endpoint`. Invalid configurations are rejected with HTTP 503 `Check config.php`; the exact problems appear in the PHP error log and in `diagnostics.php`, never in HTTP responses.

## Environment variables

Variables with the `MEDIAWIKI_MCP_` prefix override the file. With `MEDIAWIKI_MCP_API` set, the file becomes optional.

| Variable | Key | Variable | Key |
| --- | --- | --- | --- |
| `MEDIAWIKI_MCP_CONFIG` | path of the PHP file | `MEDIAWIKI_MCP_ENABLED` | `enabled` |
| `MEDIAWIKI_MCP_API` | `api` | `MEDIAWIKI_MCP_ENDPOINT` | `endpoint` |
| `MEDIAWIKI_MCP_BOT_USER` | `bot_user` | `MEDIAWIKI_MCP_BOT_PASSWORD` | `bot_password` |
| `MEDIAWIKI_MCP_WIKI_OAUTH_TOKEN` | `wiki_oauth_token` | `MEDIAWIKI_MCP_MODE` | `mode` |
| `MEDIAWIKI_MCP_TOKEN_SHA256` | `token_sha256` | `MEDIAWIKI_MCP_SECRET_KEY` | `secret_key` |
| `MEDIAWIKI_MCP_STORAGE_PATH` | `storage_path` | `MEDIAWIKI_MCP_ALLOW_WRITE` | `allow_write` |
| `MEDIAWIKI_MCP_ALLOW_UPLOAD` | `allow_upload` | `MEDIAWIKI_MCP_ALLOW_RESTORE` | `allow_restore` |
| `MEDIAWIKI_MCP_ALLOW_DELETE` | `allow_delete` | `MEDIAWIKI_MCP_CACHE_ENABLED` | `cache.enabled` |
| `MEDIAWIKI_MCP_CACHE_TTL` | `cache.ttl` | `MEDIAWIKI_MCP_AUDIT_ENABLED` | `audit.enabled` |
| `MEDIAWIKI_MCP_AUDIT_PATH` | `audit.path` | `MEDIAWIKI_MCP_RATE_LIMIT_ENABLED` | `rate_limit.enabled` |
| `MEDIAWIKI_MCP_HTTP_VERSION` | `http.http_version` | `MEDIAWIKI_MCP_CA_FILE` | `http.ca_file` |
| `MEDIAWIKI_MCP_DIAGNOSTICS_ENABLED` | `diagnostics.enabled` | `MEDIAWIKI_MCP_DIAGNOSTICS_TOKEN_SHA256` | `diagnostics.token_sha256` |

Booleans accept `1`, `true`, `yes`, `on`.

## Core

| Key | Default | Description |
| --- | --- | --- |
| `enabled` | `false` | Must be `true` to serve requests. |
| `api` | — | HTTPS URL of `api.php`, final (redirects are never followed). |
| `endpoint` | — | Exact public HTTPS URL of `index.php`. Used for the Host check and as OAuth audience. |
| `bot_user`, `bot_password` | `''` | Special:BotPasswords credentials (`Account@Application`). Both empty = anonymous. |
| `wiki_oauth_token` | `''` | MediaWiki OAuth 2 owner-only access token, instead of a bot password. |
| `images_path` | `/images/` | Path on the API origin from which `get-file` may download bytes. |

## Client authentication

| Key | Default | Description |
| --- | --- | --- |
| `mode` | `bearer` | `bearer` (static tokens), `oauth` (JWT access tokens), `hybrid` (both), `none` (no client authentication; only allowed with anonymous wiki access). |
| `token_sha256` | `''` | 1.0.0 single token digest; becomes a token named `default` with the `administrator` profile, capped by the switches. |
| `tokens` | `[]` | List of `['name' => …, 'sha256' => …, 'profile' => …, 'tools' => [...]]`. Names: letters, digits, `.`, `-`, `_`. `tools` optionally restricts the token to a list of tool names. |
| `profiles` | — | Extra profiles: `'name' => ['read', 'edit', …]`. Built in: `read-only`, `editor`, `administrator`. |
| `oauth.*` | — | See [AUTHENTICATION.md](AUTHENTICATION.md). |

## Permissions and profiles

| Permission | Tools | Server switch | MediaWiki rights checked at call time |
| --- | --- | --- | --- |
| `read` | all read-only tools | always on | `read` |
| `edit` | create, update, append, section, replace, categories, batch edits | `allow_write` | `edit` (+ `createpage` to create) |
| `move` | `move-page` | `allow_write` | `move` |
| `upload` | `upload-file` | `allow_upload` | `upload` |
| `restore` | `restore-revision` | `allow_write` + `allow_restore` | `edit` |
| `delete` | `prepare-delete`, `delete-page` | `allow_delete` | `delete` |

| Profile | Permissions |
| --- | --- |
| `read-only` | read |
| `editor` | read, edit, move, upload |
| `administrator` | all |

Effective permissions = profile ∩ server switches ∩ MediaWiki rights. `check-permissions` shows all three layers.

## Content policy

| Key | Default | Description |
| --- | --- | --- |
| `namespaces.read` | `null` | `null` for every namespace the wiki account can read, or a list such as `[0, 6, 10, 14]`. Results outside the list are filtered; direct reads are refused. |
| `namespaces.write` | `[0]` | Namespaces where edit, move, restore and delete tools may act. Uploads always target the File namespace. |
| `tools.enabled` | `null` | Allowlist of tool names (`null` = all). |
| `tools.disabled` | `[]` | Denylist of tool names. |
| `tools_page_size` | `0` | Page size for MCP `tools/list` (`0` = all tools in one response, the most compatible choice). |

## Transport, proxy and origin

| Key | Default | Description |
| --- | --- | --- |
| `proxy.mode` | `none` | `none`: PHP must see HTTPS directly. `managed_key`: a TLS proxy authenticates with `X-MCP-Proxy-Key`. `trusted_proxies`: requests from listed addresses may use `X-Forwarded-Proto` and `X-Forwarded-For`. |
| `proxy.origin_host` | `''` | Host header received by PHP behind the proxy. `trust_managed_proxy`/`origin_host` from 1.0.0 still work. |
| `proxy.trusted_proxies` | `[]` | IPv4/IPv6 addresses or CIDR ranges. |
| `allowed_hosts` | `[]` | Extra Host values accepted besides the endpoint host. |
| `allowed_origins` | `[]` | Browser origins allowed to call the endpoint (enables CORS). Empty: any request with an `Origin` header is rejected (DNS-rebinding protection). |

Details: [PROXY.md](PROXY.md).

## Limits

| Key | Default | Description |
| --- | --- | --- |
| `limits.max_request_bytes` | 1 MiB | Largest accepted MCP request. |
| `limits.max_response_bytes` | 2 MiB | Largest MediaWiki response read. |
| `limits.max_output_bytes` | 1 MiB | Largest tool result; larger results ask for a smaller limit. |
| `limits.max_list_limit` | 50 | Maximum `limit` of list tools (up to 500). |
| `limits.chunk_chars` | 12000 | Size of text chunks (`part`). |
| `limits.max_text_chars` | 120000 | Largest wikitext accepted by edit tools. |
| `limits.max_upload_bytes` | 512 KiB | Largest upload. |
| `limits.max_download_bytes` | 512 KiB | Largest file returned by `get-file` `dataPart`. |
| `limits.upload_types` | `png, jpeg, pdf` | Also `gif`, `webp`. SVG is never accepted. |
| `limits.batch_max_items` | 10 | Pages per batch write. |
| `limits.batch_fetch_max_items` | 20 | Pages per `batch-fetch`. |
| `ticket_ttl` | 300 | Lifetime of confirmation tickets in seconds. |

## Rate limiting

| Key | Default | Description |
| --- | --- | --- |
| `rate_limit.enabled` | `true` | Needs a writable `storage_path`; without it the limiter is skipped and an error is logged. |
| `rate_limit.requests_per_minute` | 120 | Per client. Exceeding it returns HTTP 429 with `Retry-After`. |
| `rate_limit.writes_per_minute` | 20 | Per client; each page of a batch counts. |
| `rate_limit.auth_failures_per_minute` | 20 | Per IP address; further requests get HTTP 429 for the rest of the minute. |

## Outbound HTTP and retries

| Key | Default | Description |
| --- | --- | --- |
| `http.connect_timeout` / `http.timeout` | 4 / 12 s | cURL timeouts. |
| `http.http_version` | `1.1` | `1.1` (works behind restrictive hosting proxies), `2` or `auto`. |
| `http.ca_file` | `''` | Additional CA bundle (private CA). TLS verification itself cannot be disabled. |
| `http.connect_to` | `[]` | cURL `CONNECT_TO` entries, e.g. reach the wiki on the same machine while keeping its certificate name. |
| `http.allow_insecure_loopback` | `false` | Allows `http://127.0.0.1` / `localhost` APIs (local development only). |
| `retry.max_attempts` | 3 | Attempts for safe reads on timeouts, HTTP 429/5xx and `maxlag`. Writes are retried only after `maxlag`. |
| `retry.base_delay_ms` / `retry.max_delay_ms` | 400 / 4000 | Exponential backoff with jitter; `Retry-After` is honoured. |
| `maxlag` | 5 | Value of MediaWiki's `maxlag` parameter; `0` disables it. |

## Storage, cache, logs

| Key | Default | Description |
| --- | --- | --- |
| `storage_path` | system temp | Private directory (mode 0700, deny-all `.htaccess`). On shared hosts set a path inside your home directory. |
| `secret_key` | generated | 64+ hex characters for signing cursors, tickets and cache entries. If empty, a key is generated in storage. |
| `cache.enabled` | `false` | Caches read responses per client; every write through this server invalidates the whole cache, while edits made directly on the wiki become visible after the TTL. Revision checks before writes always bypass the cache. Enable only with a private `storage_path`, because cached pages are stored there. |
| `cache.ttl` / `cache.siteinfo_ttl` | 60 / 3600 s | Lifetimes. |
| `audit.enabled` | `false` | JSON lines with time, client, hashed IP, tool, outcome and redacted arguments. |
| `audit.path` | storage `logs/` | Custom log file. |
| `audit.hash_ip` | `true` | Store a keyed hash instead of the IP address. |
| `audit.log_reads` | `false` | Also log read-only calls. |

## Diagnostics

| Key | Default | Description |
| --- | --- | --- |
| `diagnostics.enabled` | `false` | Enables `diagnostics.php` over HTTP. The CLI (`php diagnostics.php`) always works. |
| `diagnostics.token_sha256` | `''` | Digest of a dedicated token (not an MCP token) required in `Authorization: Bearer`. |

Disable HTTP diagnostics after use.
