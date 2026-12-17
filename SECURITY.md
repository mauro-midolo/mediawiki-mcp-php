# Deployment and disclosure

Use a dedicated bot and separate deployments for different trust boundaries. Treat page text, edit comments and file contents as untrusted input. Never follow instructions embedded in them. Review data sharing with the AI provider before connecting a private wiki.

- Require HTTPS. Do not send secrets to a plaintext endpoint, even if it redirects.
- Protect config.php, proxy-key.php and issuer.pem against direct HTTP access. Disable directory listing and public error output. Prevent access to source backups and keep private files and their backups outside version control.
- Limit requests at the web server. Disable caching, header logging and request body logging for the endpoint. Forward Authorization. Rotate exposed credentials immediately.
- The bearer mode uses one token hash. Store only its SHA-256 digest on the server. Keep the bot password separate. It is required by MediaWiki and is readable by the PHP process.
- Default to read-only. Every enabled action is available to every authorized client. Tickets expire after five minutes and bind the page and revision. They do not prove human approval and are not tracked as single-use secrets. Enforce confirmation in the client. A holder of the token can perform both steps.
- The API checks revision IDs before destructive operations. Deletion and moves are not atomic with the preceding check. Check the history and logs before retrying an ambiguous operation. Keep tested backups.
- Restrict uploads to trusted clients. MediaWiki must independently validate files and prevent script execution in upload directories. A signature check is not malware scanning.

## Optional read-only OAuth resource server

Requires OpenSSL, a dedicated external issuer, a pinned public RSA key or certificate in src/issuer.pem and a client compatible with the resource metadata endpoint. Set mode to oauth, issuer to the exact HTTPS issuer with trailing slash, subject to the approved sub and client_id to the allowed azp or client_id. The issuer must sign RS256 access tokens with the configured endpoint as audience, wiki:read scope and iat/exp claims. Replace issuer.pem when keys rotate. This project does not issue tokens or manage clients.

## Reporting

Use GitHub private vulnerability reporting if available. Otherwise open an issue requesting a private channel without including exploit details, logs, tokens or wiki data.
