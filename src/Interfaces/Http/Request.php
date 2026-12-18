<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http;

use MultiPOS\Domain\Shared\Exception\AuthorizationException;
use MultiPOS\Domain\Tenancy\Contract\TenantContextInterface;

final readonly class Request
{
    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers
     * @param array<string, mixed> $body
     * @param array<string, string> $routeParams
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        public array $headers = [],
        public array $body = [],
        public array $routeParams = [],
        public ?TenantContextInterface $tenantContext = null,
    ) {}

    public static function fromGlobals(): self
    {
        $method = strtoupper(is_string($_SERVER['REQUEST_METHOD'] ?? null) ? $_SERVER['REQUEST_METHOD'] : 'GET');
        $rawUri = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';
        $scriptName = is_string($_SERVER['SCRIPT_NAME'] ?? null) ? $_SERVER['SCRIPT_NAME'] : '';
        $normalizedPath = self::normalizePath($rawUri, $scriptName);

        /** @var array<string, string> $query */
        $query = [];

        foreach ($_GET as $k => $v) {
            if (is_string($k) && is_scalar($v)) {
                $query[$k] = (string) $v;
            }
        }

        /** @var array<string, string> $headers */
        $headers = [];

        foreach ($_SERVER as $key => $val) {
            if (!is_string($key) || !is_string($val)) {
                continue;
            }

            if (str_starts_with($key, 'HTTP_')) {
                $headerName = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$headerName] = $val;
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH', 'AUTHORIZATION'], true)) {
                $headers[strtolower(str_replace('_', '-', $key))] = $val;
            } elseif ($key === 'REDIRECT_HTTP_AUTHORIZATION' && !isset($headers['authorization'])) {
                $headers['authorization'] = $val;
            }
        }

        if (!isset($headers['authorization']) && function_exists('getallheaders')) {
            foreach (getallheaders() as $hKey => $hVal) {
                if (is_string($hKey) && strtolower($hKey) === 'authorization' && is_string($hVal)) {
                    $headers['authorization'] = $hVal;
                }
            }
        }

        $rawBody = file_get_contents('php://input');
        /** @var array<string, mixed> $body */
        $body = [];

        if (is_string($rawBody) && trim($rawBody) !== '') {
            $decoded = json_decode($rawBody, true);

            if (is_array($decoded)) {
                foreach ($decoded as $k => $v) {
                    if (is_string($k)) {
                        $body[$k] = $v;
                    }
                }
            }
        }

        return new self($method, $normalizedPath, $query, $headers, $body);
    }

    public static function normalizePath(string $rawUri, string $scriptName): string
    {
        $path = parse_url($rawUri, PHP_URL_PATH);
        $normalizedPath = is_string($path) ? $path : '/';

        // Normaliza subdirectorio de despliegue (insensible a mayusculas/minusculas en Windows/XAMPP)
        $cleanScript = str_replace('\\', '/', $scriptName);

        if ($cleanScript !== '' && strncasecmp($normalizedPath, $cleanScript, strlen($cleanScript)) === 0) {
            $normalizedPath = substr($normalizedPath, strlen($cleanScript));
        } else {
            $baseDir = rtrim(dirname($cleanScript), '/');

            if ($baseDir !== '' && $baseDir !== '.' && strncasecmp($normalizedPath, $baseDir, strlen($baseDir)) === 0) {
                $afterBase = substr($normalizedPath, strlen($baseDir));

                if ($afterBase === '' || str_starts_with($afterBase, '/')) {
                    $normalizedPath = $afterBase;
                }
            }
        }

        return $normalizedPath === '' ? '/' : $normalizedPath;
    }

    public function header(string $name): ?string
    {
        $lower = strtolower($name);

        foreach ($this->headers as $k => $v) {
            if (strtolower($k) === $lower) {
                return $v;
            }
        }

        return null;
    }

    public function queryParam(string $key): ?string
    {
        return $this->query[$key] ?? null;
    }

    public function routeParam(string $key): string
    {
        return $this->routeParams[$key] ?? '';
    }

    public function requireContext(): TenantContextInterface
    {
        if ($this->tenantContext === null) {
            throw new AuthorizationException('Contexto de autenticacion no disponible.');
        }

        return $this->tenantContext;
    }

    /**
     * @param array<string, string> $routeParams
     */
    public function withRouteParams(array $routeParams): self
    {
        return new self(
            method: $this->method,
            path: $this->path,
            query: $this->query,
            headers: $this->headers,
            body: $this->body,
            routeParams: $routeParams,
            tenantContext: $this->tenantContext,
        );
    }

    public function withTenantContext(TenantContextInterface $context): self
    {
        return new self(
            method: $this->method,
            path: $this->path,
            query: $this->query,
            headers: $this->headers,
            body: $this->body,
            routeParams: $this->routeParams,
            tenantContext: $context,
        );
    }
}
