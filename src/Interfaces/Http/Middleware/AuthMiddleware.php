<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http\Middleware;

use MultiPOS\Domain\Shared\Exception\AuthorizationException;
use MultiPOS\Domain\Tenancy\Contract\TokenServiceInterface;
use MultiPOS\Domain\Tenancy\Contract\UserRepositoryInterface;
use MultiPOS\Interfaces\Http\Request;
use MultiPOS\Interfaces\Http\Response;

final readonly class AuthMiddleware implements MiddlewareInterface
{
    public function __construct(
        private TokenServiceInterface $tokenService,
        private UserRepositoryInterface $userRepository,
    ) {}

    public function handle(Request $request, callable $next): Response
    {
        $authHeader = $request->header('authorization');

        if ($authHeader === null || !str_starts_with($authHeader, 'Bearer ')) {
            throw new AuthorizationException('Token Bearer requerido en el encabezado Authorization.');
        }

        $token = trim(substr($authHeader, 7));

        if ($token === '') {
            throw new AuthorizationException('Token Bearer vacio.');
        }

        $context = $this->tokenService->parseContext($token);
        $user = $this->userRepository->findById($context->userId());

        if ($user === null || !$user->isActive()) {
            throw new AuthorizationException('Sesion revocada: el usuario no existe o se encuentra inactivo.');
        }

        $sameTenant = ($user->tenantId() === null && $context->tenantId() === null)
            || ($user->tenantId() !== null && $context->tenantId() !== null && $user->tenantId()->equals($context->tenantId()));

        if ($user->role() !== $context->role() || !$sameTenant) {
            throw new AuthorizationException('Sesion desactualizada: los permisos del usuario han cambiado. Inicie sesion nuevamente.');
        }

        return $next($request->withTenantContext($context));
    }
}
