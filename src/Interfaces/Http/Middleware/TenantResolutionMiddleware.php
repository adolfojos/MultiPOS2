<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http\Middleware;

use MultiPOS\Domain\Shared\Exception\TenantIsolationViolationException;
use MultiPOS\Interfaces\Http\Request;
use MultiPOS\Interfaces\Http\Response;

final readonly class TenantResolutionMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, callable $next): Response
    {
        $context = $request->requireContext();
        $headerTenantId = $request->header('x-tenant-id');

        if ($context->tenantId() !== null && $headerTenantId !== null && trim($headerTenantId) !== '') {
            if (strtolower(trim($headerTenantId)) !== $context->tenantId()->value()) {
                throw new TenantIsolationViolationException(
                    'El encabezado X-Tenant-ID no coincide con el comercio autenticado en la sesion.',
                );
            }
        }

        return $next($request);
    }
}
