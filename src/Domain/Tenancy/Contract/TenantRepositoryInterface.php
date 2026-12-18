<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Tenancy\Contract;

use MultiPOS\Domain\Shared\ValueObject\Rif;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Tenancy\Entity\Tenant;

interface TenantRepositoryInterface
{
    public function findById(TenantId $tenantId): ?Tenant;

    public function findByRif(Rif $rif): ?Tenant;

    /**
     * @return list<Tenant>
     */
    public function findAll(): array;

    public function save(Tenant $tenant): void;
}
