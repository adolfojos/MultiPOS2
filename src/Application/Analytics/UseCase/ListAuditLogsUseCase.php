<?php

declare(strict_types=1);

namespace MultiPOS\Application\Analytics\UseCase;

use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\Shared\ValueObject\TenantId;

final readonly class ListAuditLogsUseCase
{
    public function __construct(
        private AuditLogRepositoryInterface $auditLogRepository,
    ) {}

    /**
     * @return list<AuditLog>
     */
    public function execute(TenantId $tenantId, int $limit = 100, int $offset = 0): array
    {
        return $this->auditLogRepository->findByTenant($tenantId, $limit, $offset);
    }
}
