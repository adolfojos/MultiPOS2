<?php

declare(strict_types=1);

namespace MultiPOS\Application\Tenancy\UseCase;

use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;
use MultiPOS\Domain\Tenancy\Entity\Tenant;
use MultiPOS\Domain\Tenancy\ValueObject\TenantStatus;

final readonly class ChangeTenantStatusUseCase
{
    public function __construct(
        private TenantRepositoryInterface $tenantRepository,
        private AuditLogRepositoryInterface $auditLogRepository,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    public function execute(
        TenantId $tenantId,
        Uuid $actorSuperAdminId,
        TenantStatus $newStatus,
        ?string $reason = null,
    ): Tenant {
        $tenant = $this->tenantRepository->findById($tenantId);

        if ($tenant === null) {
            throw new EntityNotFoundException('Tenant', $tenantId->value());
        }

        $previousStatus = $tenant->status();
        $tenant->changeStatus($newStatus);
        $this->tenantRepository->save($tenant);

        $this->auditLogRepository->append(new AuditLog(
            id: $this->uuidGenerator->generate(),
            tenantId: $tenantId,
            actorUserId: $actorSuperAdminId,
            action: 'TENANT_STATUS_CHANGED',
            entityType: 'Tenant',
            entityId: $tenantId->value(),
            metadata: [
                'from' => $previousStatus->value,
                'to' => $newStatus->value,
                'reason' => $reason,
            ],
            occurredAt: $this->clock->now(),
        ));

        return $tenant;
    }
}
