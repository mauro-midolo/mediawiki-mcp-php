# Reverse proxies, Host and Origin

The server only answers requests that arrived over HTTPS for the configured host. How it decides depends on `proxy.mode`.

## Direct mode (`proxy.mode: none`, default)

PHP itself must see HTTPS (`$_SERVER['HTTPS']` is `on`/`1`, or `REQUEST_SCHEME` is `https`) and the `Host` header must equal the host (and port) of `endpoint`, or one of `allowed_hosts`. `X-Forwarded-*` headers are ignored.

## Managed proxy key (`proxy.mode: managed_key`)

Use this when a TLS-terminating proxy (for example Nginx on another machine) forwards to an origin whose PHP does not see HTTPS. The proxy proves itself with a secret header. This is the 1.0.0 `trust_managed_proxy` mode, still configured the same way.

1. Generate an independent key: `php -r '$t = bin2hex(random_bytes(32)); echo $t, PHP_EOL, hash("sha256", $t), PHP_EOL;'`
2. Configure the proxy to send `X-MCP-Proxy-Key: <first line>` (see [examples/nginx-reverse-proxy.conf.example](../examples/nginx-reverse-proxy.conf.example)).
3. Create `config/proxy-key.php` containing the digest:

   ```php
   <?php
   return 'REPLACE_WITH_64_CHARACTER_LOWERCASE_HASH';
   ```

4. Set:

   ```php
   'proxy' => ['mode' => 'managed_key', 'origin_host' => 'origin.example.org'],
   ```

The origin accepts a request only if `Host` equals `origin_host`, `X-Forwarded-Proto` is exactly `https` and the key matches. The client IP used for rate limits is the right-most `X-Forwarded-For` address.

Check: an anonymous POST through the public host returns 401; a direct POST to the origin without the key returns 403.

## Trusted proxies (`proxy.mode: trusted_proxies`)

Use this for a proxy on the same host or private network (Cloudflare Tunnel, a load balancer, Docker ingress) that you can identify by address.

```php
'proxy' => ['mode' => 'trusted_proxies', 'trusted_proxies' => ['127.0.0.1', '10.0.0.0/8', '2001:db8::/32']],
```

- `REMOTE_ADDR` must be in the list, otherwise 403.
- `X-Forwarded-Proto` must be exactly `https`.
- `Host` must match the endpoint host (forward it unchanged: `proxy_set_header Host $host`).
- The client IP is the right-most `X-Forwarded-For` address that is not itself a trusted proxy, which prevents clients from spoofing their address.

## Origin header and browsers

MCP servers must validate `Origin` to prevent DNS-rebinding attacks. By default any request carrying an `Origin` header is rejected with 403, which is right for server-side clients. To allow a browser-based client, list its exact origin:

```php
'allowed_origins' => ['https://app.example.org'],
```

Allowed origins receive CORS headers, and preflight `OPTIONS` requests are answered.

## Proxy checklist

- Forward the `Authorization` header and nothing that identifies users to the wiki (cookies are stripped in the example).
- Disable caching (`proxy_cache off`) and buffering limits that are smaller than your request limit.
- Do not log request bodies or the `Authorization` header.
- Keep the connection from proxy to origin on HTTPS with certificate verification when it crosses a network.
- Raise `proxy_read_timeout` above `http.timeout` × `retry.max_attempts` for long batch operations.
