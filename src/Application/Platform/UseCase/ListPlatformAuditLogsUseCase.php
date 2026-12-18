<?php

declare(strict_types=1);

namespace MultiPOS\Application\Platform\UseCase;

use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;

final readonly class ListPlatformAuditLogsUseCase
{
    public function __construct(
        private AuditLogRepositoryInterface $auditLogRepository,
    ) {}

    /**
     * @return list<AuditLog>
     */
    public function execute(int $limit = 100, int $offset = 0): array
    {
        return $this->auditLogRepository->findGlobal($limit, $offset);
    }
}
