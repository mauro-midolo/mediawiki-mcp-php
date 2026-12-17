<?php

declare(strict_types=1);

namespace MediaWikiMcp\MCP;

/** A JSON-RPC error with an optional HTTP status and extra headers. */
final class ProtocolError extends \RuntimeException
{
    public const PARSE_ERROR = -32700;
    public const INVALID_REQUEST = -32600;
    public const METHOD_NOT_FOUND = -32601;
    public const INVALID_PARAMS = -32602;
    public const INTERNAL_ERROR = -32603;
    public const RESOURCE_NOT_FOUND_LEGACY = -32002;
    public const HEADER_MISMATCH = -32020;
    public const MISSING_CLIENT_CAPABILITY = -32021;
    public const UNSUPPORTED_VERSION = -32022;

    /** @param array<string, string> $headers */
    public function __construct(
        int $code,
        string $message,
        public readonly mixed $data = null,
        public readonly int $httpStatus = 200,
        public readonly array $headers = [],
    ) {
        parent::__construct($message, $code);
    }

    public function toArray(): array
    {
        $e = ['code' => $this->getCode(), 'message' => $this->getMessage()];
        if ($this->data !== null) {
            $e['data'] = $this->data;
        }
        return $e;
    }
}
