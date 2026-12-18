<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http;

use MultiPOS\Domain\Shared\Exception\AuthorizationException;
use MultiPOS\Domain\Shared\Exception\DomainException;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\Exception\InsufficientStockException;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\Exception\LicenseExpiredException;
use MultiPOS\Domain\Shared\Exception\TenantIsolationViolationException;
use MultiPOS\Interfaces\Http\Middleware\MiddlewareInterface;
use Throwable;

final class Router
{
    /**
     * @var list<array{method: string, pattern: string, regex: string, handler: callable(Request): Response, middlewares: list<MiddlewareInterface>}>
     */
    private array $routes = [];

    /**
     * @param callable(Request): Response $handler
     * @param list<MiddlewareInterface> $middlewares
     */
    public function add(string $method, string $pattern, callable $handler, array $middlewares = []): void
    {
        $regex = '#^' . preg_replace('/\{([a-zA-Z0-9_]+)\}/', '(?P<$1>[^/]+)', $pattern) . '$#';

        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => $pattern,
            'regex' => $regex,
            'handler' => $handler,
            'middlewares' => $middlewares,
        ];
    }

    public function dispatch(Request $request): Response
    {
        if ($request->method === 'OPTIONS') {
            return new Response(204, '', [
                'Access-Control-Allow-Origin' => '*',
                'Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
                'Access-Control-Allow-Headers' => 'Authorization, Content-Type, X-Tenant-ID',
            ]);
        }

        foreach ($this->routes as $route) {
            if ($route['method'] !== $request->method) {
                continue;
            }

            if (preg_match($route['regex'], $request->path, $matches) !== 1) {
                continue;
            }

            /** @var array<string, string> $params */
            $params = [];

            foreach ($matches as $key => $value) {
                if (is_string($key)) {
                    $params[$key] = urldecode($value);
                }
            }

            $matchedRequest = $request->withRouteParams($params);

            return $this->runPipeline($matchedRequest, $route['handler'], $route['middlewares']);
        }

        return JsonResponder::error('ROUTE_NOT_FOUND', sprintf('Ruta no encontrada: %s %s', $request->method, $request->path), 404);
    }

    /**
     * @param callable(Request): Response $handler
     * @param list<MiddlewareInterface> $middlewares
     */
    private function runPipeline(Request $request, callable $handler, array $middlewares): Response
    {
        $pipeline = $handler;

        foreach (array_reverse($middlewares) as $middleware) {
            $next = $pipeline;
            $pipeline = static fn(Request $req): Response => $middleware->handle($req, $next);
        }

        try {
            return $pipeline($request);
        } catch (LicenseExpiredException $e) {
            return JsonResponder::error($e->errorCode, $e->getMessage(), 402);
        } catch (TenantIsolationViolationException $e) {
            return JsonResponder::error($e->errorCode, $e->getMessage(), 403);
        } catch (AuthorizationException $e) {
            $status = str_contains($e->getMessage(), 'Token')
                || str_contains($e->getMessage(), 'JWT')
                || str_contains($e->getMessage(), 'Credenciales')
                || str_contains($e->getMessage(), 'Sesion')
                ? 401
                : 403;

            return JsonResponder::error($e->errorCode, $e->getMessage(), $status);
        } catch (EntityNotFoundException $e) {
            return JsonResponder::error($e->errorCode, $e->getMessage(), 404);
        } catch (InsufficientStockException $e) {
            return JsonResponder::error($e->errorCode, $e->getMessage(), 409);
        } catch (InvalidValueException $e) {
            return JsonResponder::error($e->errorCode, $e->getMessage(), 422);
        } catch (DomainException $e) {
            return JsonResponder::error($e->errorCode, $e->getMessage(), 400);
        } catch (Throwable $e) {
            return JsonResponder::error('INTERNAL_ERROR', $e->getMessage(), 500);
        }
    }
}
