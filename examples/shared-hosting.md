# Shared hosting (cPanel, Plesk, DirectAdmin and similar)

Typical layout on a shared account (`/home/account`):

```
/home/account/
├── public_html/              web root
│   └── mcp/                  contents of src/ (index.php, .htaccess, classes…)
├── config/                   NOT reachable from the web
│   └── config.php
└── mcp-storage/              private, writable by PHP
```

`index.php` finds `../config/config.php` automatically only when `config/` sits next to the `mcp/` folder. Here `mcp/` is inside `public_html/`, so either:

- put the folder at `public_html/config/` (protected by its `.htaccess` on Apache/LiteSpeed), or
- keep it at `/home/account/config/` and set the environment variable in `public_html/mcp/.htaccess`:

  ```apache
  SetEnv MEDIAWIKI_MCP_CONFIG /home/account/config/config.php
  ```

  (Some hosts disable `SetEnv`; in that case use the first option.)

## Steps

1. In the hosting panel select **PHP 8.1 or later** for the domain or folder and make sure the `curl` extension is enabled (`openssl` too for OAuth).
2. Upload the files with the file manager or SFTP. Do not upload `tests/` or `vendor/`.
3. Create `mcp-storage/` and set in `config.php`:

   ```php
   'storage_path' => '/home/account/mcp-storage',
   'secret_key' => '…64 hex characters…',
   ```

4. Check from SSH if available: `php public_html/mcp/diagnostics.php`. Without SSH, enable HTTP diagnostics temporarily (`diagnostics.enabled` and `diagnostics.token_sha256`) and call:

   ```sh
   curl -s https://wiki.example.org/mcp/diagnostics.php -H "Authorization: Bearer $DIAG_TOKEN"
   ```

   Disable it afterwards.

## Common problems

- **401 although the token is right**: the host strips `Authorization` (CGI). The bundled `.htaccess` restores it; make sure it was uploaded (hidden files are sometimes skipped).
- **`cURL error … (connect)` or `Outbound proxy refused CONNECT`**: the host blocks outbound HTTPS. Ask support to allow your wiki's host, or host the MCP folder on the same account as the wiki and use `http.connect_to` to reach it locally while keeping TLS verification.
- **Storage warnings**: the system temp directory may be shared between customers. Always set a private `storage_path`.
- **Wrong PHP version for the folder**: some panels set the version per directory; check `php.version` in diagnostics.
- **Wiki and MCP on the same account behind Cloudflare or a CDN**: configure `proxy.mode` as described in [docs/PROXY.md](../docs/PROXY.md).
