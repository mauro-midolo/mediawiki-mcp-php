# Contributing

Thanks for helping! Bug reports, documentation fixes, new tools and security reviews are all welcome.

## Ground rules

- The server must keep running on plain PHP hosting: **no runtime dependencies**, no extra database, no always-on process. Development tools go in `require-dev`.
- Support PHP 8.1 to 8.5. Avoid syntax newer than 8.1 (readonly classes, typed class constants, property hooks).
- Code, comments and main documentation are in English; keep [docs/ITALIANO.md](docs/ITALIANO.md) in sync for user-facing changes.
- Read-only stays the default. Write tools must check the revision ID, the namespace policy and the wiki rights; multi-page or destructive operations need a preview and a single-use ticket.
- Use **synthetic data only** in tests and examples. Never commit credentials, real hostnames, private wiki content or configuration files.
- Security issues go through [SECURITY.md](SECURITY.md), not public issues.

## Development setup

```sh
composer install
vendor/bin/phpunit                 # unit + integration (simulated wiki, local HTTP and TLS servers)
vendor/bin/phpstan analyse         # static analysis, level 5
vendor/bin/phpcs                   # PSR-12 code style (vendor/bin/phpcbf fixes most issues)
php src/diagnostics.php --offline  # quick configuration check
```

On Windows, OpenSSL key generation in the tests needs `OPENSSL_CONF` to point to an `openssl.cnf` (for example the one shipped in `extras/ssl` of the PHP zip).

### Live MediaWiki tests (optional)

`tests/Live` calls every tool against a real MediaWiki. It only runs against loopback addresses:

```sh
bash tests/Live/setup-mediawiki.sh 1.43 8089   # needs Docker; creates a throwaway wiki on 127.0.0.1:8089
MEDIAWIKI_MCP_LIVE_API=http://127.0.0.1:8089/api.php \
MEDIAWIKI_MCP_LIVE_BOT_USER=Admin@MCP \
MEDIAWIKI_MCP_LIVE_BOT_PASSWORD=0123456789abcdefghijklmnopqrstuv \
vendor/bin/phpunit --testsuite live
docker rm -f mcp-mw-1-43
```

Never point this suite at a production wiki.

## Adding a tool

1. Add it to the right class in `src/Tools/Catalog/` with a clear title and description, a strict input schema (`Schema::*`), an output schema and the correct permission.
2. Use the `ToolContext` helpers for queries, pagination, namespace checks, wiki rights and saving text.
3. Extend `tests/Support/MockWiki.php` if it needs new API modules, add integration tests, and add a step to `tests/Live/LiveMediaWikiTest.php`.
4. Regenerate the reference with `php .github/scripts/tools-table.php` and update `docs/TOOLS.md`, the README table, `CHANGELOG.md` and `docs/ITALIANO.md`.

## Pull requests

- Keep changes focused; one topic per pull request.
- Fill in the pull request template; CI must pass.
- Describe behaviour changes in `CHANGELOG.md` under *Unreleased*.
- Breaking changes (tool names, inputs, configuration keys, defaults that reduce security) need a major version; discuss them in an issue first.

By contributing you agree that your contributions are licensed under the MIT License and that you follow the [Code of Conduct](CODE_OF_CONDUCT.md).
