<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Security;

use MultiPOS\Domain\Shared\Exception\AuthorizationException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Contract\TenantContextInterface;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;

final readonly class RequestTenantContext implements TenantContextInterface
{
    public function __construct(
        private Uuid $userId,
        private UserRole $role,
        private ?TenantId $tenantId,
    ) {}

    public function userId(): Uuid
    {
        return $this->userId;
    }

    public function role(): UserRole
    {
        return $this->role;
    }

    public function tenantId(): ?TenantId
    {
        return $this->tenantId;
    }

    public function requireTenantId(): TenantId
    {
        if ($this->tenantId === null) {
            throw new AuthorizationException('Esta operacion requiere un contexto de comercio (tenant) activo.');
        }

        return $this->tenantId;
    }
}
