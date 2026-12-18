<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Tenancy\Contract;

use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;

interface TenantContextInterface
{
    public function userId(): Uuid;

    public function role(): UserRole;

    public function tenantId(): ?TenantId;

    public function requireTenantId(): TenantId;
}
