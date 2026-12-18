<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Analytics\Contract;

use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\Shared\ValueObject\TenantId;

interface AuditLogRepositoryInterface
{
    public function append(AuditLog $log): void;

    /**
     * @return list<AuditLog>
     */
    public function findByTenant(TenantId $tenantId, int $limit = 100, int $offset = 0): array;

    /**
     * @return list<AuditLog>
     */
    public function findGlobal(int $limit = 100, int $offset = 0): array;
}
