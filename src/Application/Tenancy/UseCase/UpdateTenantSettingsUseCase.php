<?php

declare(strict_types=1);

namespace MultiPOS\Application\Tenancy\UseCase;

use MultiPOS\Application\Tenancy\DTO\UpdateTenantSettingsInput;
use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;
use MultiPOS\Domain\Tenancy\Entity\Tenant;

final readonly class UpdateTenantSettingsUseCase
{
    public function __construct(
        private TenantRepositoryInterface $tenantRepository,
        private AuditLogRepositoryInterface $auditLogRepository,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    public function execute(TenantId $tenantId, Uuid $actorUserId, UpdateTenantSettingsInput $input): Tenant
    {
        $tenant = $this->tenantRepository->findById($tenantId);

        if ($tenant === null) {
            throw new EntityNotFoundException('Tenant', $tenantId->value());
        }

        $tenant->updateSettings(
            businessName: $input->businessName,
            fiscalData: $input->fiscalData,
            ticketConfig: $input->ticketConfig,
            themeConfig: $input->themeConfig,
            bankAccounts: $input->bankAccounts,
            useManualExchangeRate: $input->useManualExchangeRate,
        );

        $this->tenantRepository->save($tenant);

        $this->auditLogRepository->append(new AuditLog(
            id: $this->uuidGenerator->generate(),
            tenantId: $tenantId,
            actorUserId: $actorUserId,
            action: 'TENANT_SETTINGS_UPDATED',
            entityType: 'Tenant',
            entityId: $tenantId->value(),
            metadata: ['dark_mode' => $input->themeConfig->darkModeEnabled],
            occurredAt: $this->clock->now(),
        ));

        return $tenant;
    }
}
