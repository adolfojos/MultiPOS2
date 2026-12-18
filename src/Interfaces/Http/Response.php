<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http;

final readonly class Response
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public int $statusCode,
        public string $body,
        public array $headers = ['Content-Type' => 'application/json; charset=utf-8'],
    ) {}

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $extraHeaders
     */
    public static function json(array $payload, int $statusCode = 200, array $extraHeaders = []): self
    {
        $headers = array_merge(['Content-Type' => 'application/json; charset=utf-8'], $extraHeaders);

        return new self(
            statusCode: $statusCode,
            body: (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            headers: $headers,
        );
    }

    /**
     * @param array<string, string> $extraHeaders
     */
    public static function raw(string $body, string $contentType, int $statusCode = 200, array $extraHeaders = []): self
    {
        $headers = array_merge(['Content-Type' => $contentType], $extraHeaders);

        return new self($statusCode, $body, $headers);
    }

    public function withHeader(string $name, string $value): self
    {
        $headers = $this->headers;
        $headers[$name] = $value;

        return new self($this->statusCode, $this->body, $headers);
    }

    /**
     * @return array<string, mixed>
     */
    public function decodedJson(): array
    {
        $decoded = json_decode($this->body, true);

        if (!is_array($decoded)) {
            return [];
        }

        $result = [];

        foreach ($decoded as $k => $v) {
            if (is_string($k)) {
                $result[$k] = $v;
            }
        }

        return $result;
    }

    public function send(): void
    {
        http_response_code($this->statusCode);

        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }

        echo $this->body;
    }
}
