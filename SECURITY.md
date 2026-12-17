# Security

## Supported versions

| Version | Supported |
| --- | --- |
| 1.5.x | Yes |
| 1.0.x | Security fixes until 1.5.0 is published as a release |

## Reporting a vulnerability

Use [GitHub private vulnerability reporting](https://github.com/mauro-midolo/mediawiki-mcp-php/security/advisories/new). If that is unavailable, open an issue asking for a private channel **without** exploit details, logs, tokens or wiki data. You will get an acknowledgement within 7 days. Please allow time for a fix before public disclosure.

## Threat model

The server sits between AI clients on the Internet and a wiki account that may have write rights. It protects against:

- unauthenticated or over-privileged clients (tokens, profiles, permission intersection, rate limits, brute-force throttling);
- forged or replayed confirmations (HMAC-signed, client-bound, single-use, short-lived tickets);
- concurrent edits (revision ID checks, `baserevid`/`basetimestamp`);
- request smuggling through proxies and DNS rebinding (Host, HTTPS, proxy key or trusted proxies, Origin allowlist);
- SSRF and path traversal (fixed API URL, no redirects, HTTPS only, downloads restricted to `images_path` on the API origin with size and SHA-1 checks, hashed storage file names);
- resource exhaustion (request, response, output, upload and batch limits, JSON depth limit, timeouts);
- information disclosure (generic HTTP errors, MediaWiki error codes without their info text, no stack traces, redacted logs, security headers).

It **cannot** protect against:

- **prompt injection**: wiki pages may contain instructions aimed at the AI. The server's instructions and prompts tell clients to treat content as data, but only the client and the user can refuse harmful actions;
- a client that sets `confirmed: true` without asking a human. Tickets prove a preview happened, not that a person approved it;
- a compromised web server or PHP process, which can read the bot password;
- other tenants of a shared hosting account running PHP as the same system user.

## Hardening checklist

- [ ] HTTPS only; `endpoint` and `api` use their final URLs.
- [ ] `config.php`, `proxy-key.php` and `issuer.pem` are outside the web root, or protected by the bundled `.htaccess` / Nginx rules. No backups (`*.bak`, `*~`) next to them.
- [ ] Directory listing and `display_errors` are off.
- [ ] A dedicated wiki account with the fewest rights; bot-password grants match the enabled switches; IP ranges restricted when possible.
- [ ] One token per client with the narrowest profile; tokens kept in the client's secret store and rotated if exposed.
- [ ] `secret_key` and a private `storage_path` configured (especially on shared hosting, where the system temp directory may be shared).
- [ ] Write switches off until needed; `namespaces.write` as small as possible; tested wiki backups.
- [ ] Rate limits on; the web server or proxy also limits requests and does not log bodies or the `Authorization` header.
- [ ] Cache enabled only with a private `storage_path` (cached pages are stored there).
- [ ] Audit log enabled if several people or clients have write access; logs reviewed and rotated.
- [ ] `diagnostics.enabled` stays off except during checks.
- [ ] Uploads restricted to trusted clients; MediaWiki validates files and prevents script execution in its upload directory. The server's signature check is not malware scanning.

## Design notes

- Only SHA-256 digests of client tokens are stored. The bot password must be stored in clear because MediaWiki requires it; protect the configuration file accordingly.
- The bot session lives only in memory for one HTTP request; cookies are never written to disk.
- TLS verification cannot be turned off. Use `http.ca_file` for private certificate authorities.
- Deletion and moves are not atomic with the preceding revision check. If an operation reports "Unknown outcome", check the page history and logs before retrying; the server never retries writes automatically, except after a MediaWiki `maxlag` rejection.
- There is no bulk deletion tool by design.
