<?php
// Copy to config.php on the server. Keep that file private.
return [
    'enabled' => false,
    'api' => 'https://wiki.example.org/w/api.php',
    'endpoint' => 'https://wiki.example.org/mcp/index.php',
    'bot_user' => 'ExampleBot@MCP',
    'bot_password' => '',
    'mode' => 'bearer',
    'token_sha256' => '',
    // Enable only when the reverse proxy sets its own X-MCP-Proxy-Key.
    'trust_managed_proxy' => false,
    'origin_host' => 'origin.example.org',
    // Optional path on the same origin as the wiki API for get-file dataPart.
    'images_path' => '/images/',
    // Optional read-only OAuth resource server settings.
    'issuer' => '',
    'client_id' => '',
    'subject' => '',
    'allow_write' => false,
    'allow_restore' => false,
    'allow_upload' => false,
    'allow_delete' => false,
];
