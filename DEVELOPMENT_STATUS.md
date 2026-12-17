# Development status

Branch: `feature/mcp-evolution` · Target version: **1.5.0** (unreleased) · Last update: 2026-12-17

## Completed

| Phase | Work | Notes |
| --- | --- | --- |
| 1 Analysis | Full review of 1.0.0; MCP specs 2025-03-26 → 2026-07-28 and MediaWiki Action API checked | Findings in the pull request description |
| 2 Security | Multi-token profiles, permission intersection, OAuth improvements, rate limiting, strict validation, single-use tickets, audit log, proxy/Host/Origin controls, TLS, limits, secret hygiene | |
| 3 Tools | 47 new tools (69 total), 22 originals unchanged; requested duplicates mapped to existing tools | docs/TOOLS.md |
| 4 MCP | Dual-era protocol (2025-x with initialize, 2026-07-28 stateless), output schemas, annotations, resources, templates, 7 prompts, pagination, error semantics | |
| 5 Performance | Signed per-client cache with invalidation, retries with backoff for safe reads, maxlag, timeouts, size limits, HTTP version, one login per request | |
| 6 Architecture | PSR-4 modules without runtime Composer; migration guide | docs/ARCHITECTURE.md, docs/MIGRATION.md |
| 7 Config/diagnostics | Env overrides, tool toggles, profiles, namespaces, limits, proxy, cache, logs; diagnostics CLI/HTTP (off by default) | |
| 8 Tests/CI | PHPUnit unit/integration/e2e/TLS, live suite, GitHub Actions (syntax, PHP 8.1–8.5, PHPStan, PHPCS, deps, gitleaks, live MediaWiki, package, draft release) | |
| 9 Docs | README, CHANGELOG, CONTRIBUTING, SECURITY, ROADMAP, CODE_OF_CONDUCT, docs/*, examples, issue/PR templates | |
| 10 Versioning | SemVer roadmap; code version 1.5.0; no tags or releases created | |

## Test results (local, 2026-12-17)

| Suite | Environment | Result |
| --- | --- | --- |
| Unit + integration + e2e + TLS | PHP 8.4.29 (Windows) | 111 tests, 2,597 assertions, all passing |
| Unit + integration + e2e + TLS | PHP 8.1.34 and 8.5.14 (official Docker images, Linux) | 111 tests, 2,597 assertions, all passing |
| Live, every tool | MediaWiki 1.39.17 (Docker, SQLite, `it`) | 1 test, 725 assertions, passing |
| Live, every tool | MediaWiki 1.43.14 | 725 assertions, passing |
| Live, every tool | MediaWiki 1.47.1 | 725 assertions, passing |
| PHPStan level 5 | src + tests | no errors |
| PHPCS PSR-12 | src + tests + config | no violations |

PHP 8.2 and 8.3 are covered by the CI matrix but were not run locally. The mbstring fallback is not exercised by tests (every tested PHP build ships mbstring).

## In progress

- Pull request review.

## Remaining / follow-ups

- Run the GitHub Actions workflows once on GitHub (first run of the new pipeline).
- Verify specific MCP clients end to end and document them (currently marked unverified).
- Items in ROADMAP.md "Next".
- After merging: tag `v1.5.0` (maintainer decision), publish the draft release created by the workflow, enable the release badge in README.
