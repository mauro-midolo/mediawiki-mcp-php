# Roadmap

The project follows [Semantic Versioning](https://semver.org/): minor versions add features without breaking configurations or tool calls; **2.0.0 is reserved for incompatible changes**.

## Delivered in 1.5.0 (developed together, see the [changelog](CHANGELOG.md))

| Milestone | Theme | Status |
| --- | --- | --- |
| 1.1.0 | Security and stability: modular code, multiple tokens and profiles, permission intersection, OAuth improvements, rate limiting, strict validation, single-use tickets, audit log, proxy and Origin controls | Done |
| 1.2.0 | Advanced wiki management: page, search, category, history, file, maintenance and template tools; namespace policies | Done |
| 1.3.0 | MCP resources and prompts; protocol 2026-07-28; output schemas and annotations | Done |
| 1.4.0 | Performance and caching: signed file cache, retries with backoff, maxlag, timeouts, HTTP version | Done |
| 1.5.0 | Batch operations with preview and confirmation; diagnostics | Done |

## Next (1.6.x, ideas open for discussion)

- Serve RFC 9728 metadata at `/.well-known/oauth-protected-resource` automatically when the host allows rewrites, and document recipes for common authorization servers.
- Optional ES256/EdDSA access tokens and JWKS files with `kid` selection.
- `completion/complete` for prompt arguments and resource templates (titles, categories).
- Session reuse across requests through an encrypted, opt-in cookie cache to reduce logins on busy installations.
- More maintenance reports (Ancientpages, Withoutinterwiki, Wantedtemplates, Wantedfiles) and a `get-page-quality` heuristic.
- Structured `content` blocks for images returned by `get-file`.
- Verified client guides once tested end to end with specific MCP clients.

## Possible 2.0.0 topics (breaking, not scheduled)

- Remove the 1.0.0 file layout (`config.php` next to `index.php`) and flat configuration keys.
- Require `secret_key` and a private `storage_path`.
- Drop protocol versions older than one year when clients have moved on.
- Rename tools for consistency only if clients benefit (for example `fetch` → `get-page`), keeping aliases for a transition period.

Proposals are welcome as issues using the feature request template.
