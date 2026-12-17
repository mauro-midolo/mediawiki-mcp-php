## Summary

<!-- What does this change and why? Link related issues. -->

## Type of change

- [ ] Bug fix
- [ ] New tool or feature
- [ ] Security hardening
- [ ] Documentation
- [ ] Breaking change (needs a major version)

## Checklist

- [ ] `vendor/bin/phpunit` passes, with tests for the new behaviour (synthetic data only).
- [ ] `vendor/bin/phpstan analyse` and `vendor/bin/phpcs` pass.
- [ ] No runtime dependency, database or always-on process was added; `src/` still deploys by upload.
- [ ] Write tools check the revision ID, the namespace policy and the wiki rights; multi-page writes require a preview and a ticket.
- [ ] No secrets, real hostnames or private wiki data in code, tests or docs.
- [ ] `docs/TOOLS.md`, `CHANGELOG.md` and, if user-facing, `docs/ITALIANO.md` are updated.
