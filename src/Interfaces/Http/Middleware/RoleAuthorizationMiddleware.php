<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http\Middleware;

use MultiPOS\Domain\Shared\Exception\AuthorizationException;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;
use MultiPOS\Interfaces\Http\Request;
use MultiPOS\Interfaces\Http\Response;

final readonly class RoleAuthorizationMiddleware implements MiddlewareInterface
{
    /**
     * @param list<UserRole> $allowedRoles
     */
    public function __construct(
        private array $allowedRoles,
    ) {}

    public function handle(Request $request, callable $next): Response
    {
        $context = $request->requireContext();

        if (!in_array($context->role(), $this->allowedRoles, true)) {
            throw new AuthorizationException(
                sprintf('El rol "%s" no tiene autorizacion para esta ruta.', $context->role()->value),
            );
        }

        return $next($request);
    }
}
