# Direct HTTPS on a dedicated server or VPS

The simplest secure setup: the web server terminates TLS and runs PHP for `/mcp/index.php`; no proxy headers are trusted (`proxy.mode = none`).

1. Obtain a certificate (for example with Let's Encrypt) for the host in `endpoint`.
2. Configure the web server with [apache.conf.example](apache.conf.example) or [nginx.conf.example](nginx.conf.example). Nginx must pass `HTTPS on` to PHP-FPM so the server can verify the scheme.
3. Install the code in `/var/www/mcp` and the configuration in `/var/www/config/config.php` (outside the document root), or anywhere with `MEDIAWIKI_MCP_CONFIG`.
4. Give PHP a private storage directory:

   ```sh
   install -d -m 700 -o www-data -g www-data /var/lib/mediawiki-mcp
   ```

   ```php
   'storage_path' => '/var/lib/mediawiki-mcp',
   ```

5. Restrict file permissions: `chmod 640 /var/www/config/config.php` and owner `root:www-data`.
6. If the wiki runs on the same machine, you can avoid hairpin NAT while keeping certificate checks:

   ```php
   'api' => 'https://wiki.example.org/w/api.php',
   'http' => ['connect_to' => ['wiki.example.org:443:127.0.0.1:443']],
   ```

7. Add a firewall or web server rate limit for `/mcp/index.php` in addition to the built-in limiter.
8. Run `sudo -u www-data php /var/www/mcp/diagnostics.php`.

Expected checks from outside:

```sh
curl -i https://wiki.example.org/mcp/index.php                  # 405 Use POST
curl -i -X POST https://wiki.example.org/mcp/index.php          # 401 Token required
curl -i -X POST http://wiki.example.org/mcp/index.php           # redirect or 403, never 200
```
