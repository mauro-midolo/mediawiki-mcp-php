# Optional Nginx reverse proxy

Use this only when Nginx terminates HTTPS. Put the example location inside the HTTPS server for the public endpoint. Replace the host, path and CA bundle. Keep the private origin on HTTPS. Replicate any required access controls from your other locations.

Generate an independent 32-byte random key with the README command. Set X-MCP-Proxy-Key to its raw hexadecimal value in the private Nginx configuration. Create src/proxy-key.php with the second line (the SHA-256 digest) as its return value.

```php
<?php
return 'REPLACE_WITH_64_CHARACTER_LOWERCASE_HASH';
```

Set trust_managed_proxy to true and origin_host to the exact Host received by PHP. Check the Nginx configuration before reloading. An anonymous POST through the public host should return 401. A direct POST to the origin without the proxy key must return 403. Keep all secrets out of the repository.
