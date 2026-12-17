<?php

declare(strict_types=1);

namespace MediaWikiMcp\Core;

use MediaWikiMcp\Auth\Authenticator;
use MediaWikiMcp\Auth\Principal;
use MediaWikiMcp\Cache\FileCache;
use MediaWikiMcp\Config\Config;
use MediaWikiMcp\Config\ConfigException;
use MediaWikiMcp\Config\ConfigLoader;
use MediaWikiMcp\Logging\AuditLogger;
use MediaWikiMcp\Logging\ErrorLogger;
use MediaWikiMcp\MCP\PromptProvider;
use MediaWikiMcp\MCP\ResourceProvider;
use MediaWikiMcp\MCP\Server;
use MediaWikiMcp\MediaWiki\ApiClient;
use MediaWikiMcp\MediaWiki\CurlTransport;
use MediaWikiMcp\MediaWiki\HttpTransport;
use MediaWikiMcp\Security\RateLimiter;
use MediaWikiMcp\Security\Signer;
use MediaWikiMcp\Security\Tickets;
use MediaWikiMcp\Security\TransportGuard;
use MediaWikiMcp\Tools\ToolContext;
use MediaWikiMcp\Tools\ToolRegistry;

/**
 * HTTP front controller logic: configuration, transport security, Origin,
 * authentication, rate limits and request limits, then MCP dispatch.
 */
final class Application
{
    private const SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'no-referrer',
        'X-Frame-Options' => 'DENY',
        'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'",
    ];

    private readonly \Closure $clock;

    /**
     * @param (\Closure(Config): HttpTransport)|null $transportFactory Injected in tests.
     */
    public function __construct(
        private readonly ?Config $config,
        private readonly ?\Closure $transportFactory = null,
        ?\Closure $clock = null,
        private readonly ?\Closure $sleep = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public static function fromEnvironment(): self
    {
        try {
            return new self(ConfigLoader::load());
        } catch (ConfigException $e) {
            if ($e->getMessage() !== 'Missing configuration') {
                ErrorLogger::log('Configuration error', $e);
            }
            return new self(null);
        }
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        $response = $this->process($request);
        foreach (self::SECURITY_HEADERS as $k => $v) {
            $response->headers[$k] ??= $v;
        }
        if (!isset($response->headers['Content-Type']) && $response->body !== '') {
            $response->headers['Content-Type'] = 'application/json; charset=utf-8';
        }
        return $response;
    }

    private function process(HttpRequest $request): HttpResponse
    {
        $config = $this->config;
        if ($config === null) {
            return HttpResponse::error(503, 'Missing configuration');
        }
        if (!$config->isValid()) {
            ErrorLogger::log('Invalid configuration: ' . implode('; ', $config->errors()));
            return HttpResponse::error(503, 'Check config.php');
        }

        $guard = new TransportGuard($config);
        $rejected = $guard->check($request);
        if ($rejected !== null) {
            return HttpResponse::error($rejected[0], $rejected[1]);
        }

        $mode = $config->mode();
        $oauth = in_array($mode, ['oauth', 'hybrid'], true);
        $authenticator = new Authenticator($config, $this->clock);
        if ($oauth && $authenticator->validator() === null) {
            return HttpResponse::error(503, 'Check OAuth configuration');
        }
        if ($oauth && $request->method === 'GET' && array_key_exists('metadata', $request->query)) {
            return HttpResponse::json(200, $this->resourceMetadata($config));
        }

        $cors = [];
        if ($request->hasHeader('origin')) {
            if (!$guard->originAllowed($request)) {
                return HttpResponse::error(403, $config->array('allowed_origins') === [] ? 'Server-to-server requests only.' : 'Origin not allowed');
            }
            $cors = [
                'Access-Control-Allow-Origin' => (string)$request->header('origin'),
                'Vary' => 'Origin',
                'Access-Control-Expose-Headers' => 'WWW-Authenticate',
            ];
            if ($request->method === 'OPTIONS') {
                return new HttpResponse(204, '', $cors + [
                    'Access-Control-Allow-Methods' => 'POST, OPTIONS',
                    'Access-Control-Allow-Headers' => 'Authorization, Content-Type, Accept, MCP-Protocol-Version, Mcp-Method, Mcp-Name',
                    'Access-Control-Max-Age' => '600',
                ]);
            }
        }
        if ($request->method !== 'POST') {
            return HttpResponse::error(405, 'Use POST', ['Allow' => 'POST'] + $cors);
        }

        $storage = new Storage($config->string('storage_path'));
        $limiter = $config->bool('rate_limit.enabled') ? new RateLimiter($storage, $this->clock) : null;
        $ip = $guard->clientIp();
        $failKey = 'authfail:' . $ip;
        $failLimit = $config->int('rate_limit.auth_failures_per_minute', 20);
        if ($limiter !== null && $storage->isUsable() && $limiter->exceeded($failKey, $failLimit)) {
            return HttpResponse::error(429, 'Too many failed authentication attempts', ['Retry-After' => '60'] + $cors);
        }

        $principal = $authenticator->authenticate((string)$request->header('authorization'));
        if ($principal === null) {
            if ($limiter !== null && $storage->isUsable()) {
                try {
                    $limiter->hit($failKey, PHP_INT_MAX);
                } catch (\RuntimeException $e) {
                    ErrorLogger::log('Rate limiter unavailable', $e);
                }
            }
            $challenge = 'Bearer';
            if ($oauth) {
                $scope = (string)array_key_first($config->array('oauth.scope_profiles'));
                $challenge .= ' resource_metadata="' . $config->endpoint() . '?metadata=1"' . ($scope !== '' ? ', scope="' . $scope . '"' : '');
            }
            return HttpResponse::error(401, 'Token required', ['WWW-Authenticate' => $challenge] + $cors);
        }

        if ($limiter !== null) {
            try {
                $wait = $limiter->hit('req:' . $principal->id(), $config->int('rate_limit.requests_per_minute', 120));
                if ($wait > 0) {
                    return HttpResponse::error(429, 'Rate limit exceeded', ['Retry-After' => (string)$wait] + $cors);
                }
            } catch (\RuntimeException $e) {
                ErrorLogger::log('Rate limiter unavailable', $e);
            }
        }

        if ($this->transportFactory === null && !function_exists('curl_init')) {
            return HttpResponse::error(503, 'Missing PHP cURL extension.');
        }
        $type = strtolower(trim(explode(';', (string)$request->header('content-type'))[0]));
        if ($type !== 'application/json') {
            return HttpResponse::error(415, '', $cors);
        }
        if (strlen($request->body) > $config->int('limits.max_request_bytes', 1048576)) {
            return HttpResponse::error(413, '', $cors);
        }

        $response = $this->server($config, $storage, $authenticator, $limiter)->handle($request, $principal, $ip);
        $response->headers += $cors;
        return $response;
    }

    public function server(Config $config, Storage $storage, Authenticator $authenticator, ?RateLimiter $limiter): Server
    {
        $signer = new Signer($this->secret($config, $storage));
        $tickets = new Tickets($signer, $storage->isUsable() ? $storage : null, $config->int('ticket_ttl', 300), $this->clock);
        $cache = new FileCache($storage->isUsable() ? $storage : null, $signer, $config->bool('cache.enabled'), $this->clock);
        $audit = new AuditLogger(
            $config->bool('audit.enabled'),
            $config->string('audit.path'),
            $storage,
            $config->get('audit.hash_ip') !== false,
            $signer->sign('audit-ip', 'salt')
        );
        $registry = ToolRegistry::create($config);
        $transport = $this->transportFactory !== null ? ($this->transportFactory)($config) : new CurlTransport($config);
        $clients = [];
        $context = function (Principal $p, string $tool) use ($config, $transport, $cache, $signer, $tickets, $audit, $registry, &$clients): ToolContext {
            $clients[$p->id()] ??= new ApiClient($config, $transport, $cache, $p->scopeKey(), $this->sleep);
            return new ToolContext($config, $clients[$p->id()], $p, $signer, $tickets, $audit, $registry, $tool, $this->clock);
        };
        return new Server($config, $registry, new ResourceProvider(), new PromptProvider(), $context, $audit, $limiter, $authenticator);
    }

    /** RFC 9728 protected resource metadata. */
    private function resourceMetadata(Config $config): array
    {
        return [
            'resource' => $config->endpoint(),
            'authorization_servers' => [$config->string('oauth.issuer')],
            'scopes_supported' => array_keys($config->array('oauth.scope_profiles')),
            'bearer_methods_supported' => ['header'],
            'resource_name' => $config->string('oauth.resource_name', 'MediaWiki MCP'),
        ];
    }

    /**
     * Signing secret: secret_key, else a key generated in storage, else one
     * derived from the bot password (the 1.0.0 behaviour), else from the configuration.
     */
    private function secret(Config $config, Storage $storage): string
    {
        $configured = $config->string('secret_key');
        if ($configured !== '') {
            return $configured;
        }
        $generated = $storage->generatedSecret();
        if ($generated !== null) {
            return $generated;
        }
        $material = $config->string('bot_password') . '|' . $config->string('wiki_oauth_token') . '|'
            . implode(',', array_map(static fn ($t) => is_array($t) ? (string)($t['sha256'] ?? '') : '', $config->array('tokens')));
        return hash_hmac('sha256', $config->api() . '|' . $config->endpoint(), 'mediawiki-mcp/secret|' . $material);
    }
}
