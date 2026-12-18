<?php

declare(strict_types=1);

namespace MultiPOS\Application\Tenancy\UseCase;

use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;
use MultiPOS\Domain\Tenancy\Entity\Tenant;
use MultiPOS\Domain\Tenancy\ValueObject\FiscalData;

final readonly class UpdateTenantBySuperAdminUseCase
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
        string $businessName,
        FiscalData $fiscalData,
    ): Tenant {
        $tenant = $this->tenantRepository->findById($tenantId);

        if ($tenant === null) {
            throw new EntityNotFoundException('Tenant', $tenantId->value());
        }

        $existingByRif = $this->tenantRepository->findByRif($fiscalData->rif);

        if ($existingByRif !== null && !$existingByRif->id()->equals($tenantId)) {
            throw new InvalidValueException(sprintf('El RIF %s ya pertenece a otro comercio.', $fiscalData->rif->value));
        }

        $tenant->updatePlatformProfile($businessName, $fiscalData);
        $this->tenantRepository->save($tenant);

        $this->auditLogRepository->append(new AuditLog(
            id: $this->uuidGenerator->generate(),
            tenantId: $tenantId,
            actorUserId: $actorSuperAdminId,
            action: 'TENANT_UPDATED_BY_SUPERADMIN',
            entityType: 'Tenant',
            entityId: $tenantId->value(),
            metadata: [
                'business_name' => $tenant->businessName(),
                'rif' => $fiscalData->rif->value,
            ],
            occurredAt: $this->clock->now(),
        ));

        return $tenant;
    }
}
