<?php

declare(strict_types=1);

namespace MediaWikiMcp\Core;

final class HttpResponse
{
    /** @param array<string, string> $headers */
    public function __construct(public int $status, public string $body = '', public array $headers = [])
    {
    }

    public static function json(int $status, mixed $payload, array $headers = []): self
    {
        return new self($status, Json::encode($payload), ['Content-Type' => 'application/json; charset=utf-8'] + $headers);
    }

    /** Transport-level error in the 1.0.0 format: {"error": "..."} */
    public static function error(int $status, string $message = '', array $headers = []): self
    {
        if ($message === '') {
            return new self($status, '', $headers);
        }
        return self::json($status, ['error' => $message], $headers);
    }

    public function withHeader(string $name, string $value): self
    {
        $clone = clone $this;
        $clone->headers[$name] = $value;
        return $clone;
    }

    /** @return array<string, mixed>|null */
    public function decoded(): ?array
    {
        $d = json_decode($this->body, true);
        return is_array($d) ? $d : null;
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . str_replace(["\r", "\n"], '', $value));
        }
        echo $this->body;
    }
}
