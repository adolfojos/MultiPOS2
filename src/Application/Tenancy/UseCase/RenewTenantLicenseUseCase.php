<?php

declare(strict_types=1);

namespace MultiPOS\Application\Tenancy\UseCase;

use DateTimeImmutable;
use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;
use MultiPOS\Domain\Tenancy\Entity\License;
use MultiPOS\Domain\Tenancy\Entity\Tenant;

final readonly class RenewTenantLicenseUseCase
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
        string $planCode,
        DateTimeImmutable $expiresAt,
        int $gracePeriodDays = 3,
        bool $revoked = false,
    ): Tenant {
        $tenant = $this->tenantRepository->findById($tenantId);

        if ($tenant === null) {
            throw new EntityNotFoundException('Tenant', $tenantId->value());
        }

        $now = $this->clock->now();
        $tenant->renewLicense(new License(
            planCode: $planCode,
            startsAt: $now,
            expiresAt: $expiresAt,
            gracePeriodDays: $gracePeriodDays,
            revoked: $revoked,
        ));

        $this->tenantRepository->save($tenant);

        $this->auditLogRepository->append(new AuditLog(
            id: $this->uuidGenerator->generate(),
            tenantId: $tenantId,
            actorUserId: $actorSuperAdminId,
            action: $revoked ? 'LICENSE_REVOKED' : 'LICENSE_RENEWED',
            entityType: 'Tenant',
            entityId: $tenantId->value(),
            metadata: ['plan' => $planCode, 'expires_at' => $expiresAt->format('Y-m-d')],
            occurredAt: $now,
        ));

        return $tenant;
    }
}
