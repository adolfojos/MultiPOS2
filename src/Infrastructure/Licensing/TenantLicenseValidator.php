<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Licensing;

use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Tenancy\Contract\LicenseValidatorInterface;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;
use MultiPOS\Domain\Tenancy\ValueObject\LicenseStatus;

final readonly class TenantLicenseValidator implements LicenseValidatorInterface
{
    public function __construct(
        private TenantRepositoryInterface $tenantRepository,
        private ClockInterface $clock,
    ) {}

    public function validateOrFail(TenantId $tenantId): LicenseStatus
    {
        $tenant = $this->tenantRepository->findById($tenantId);

        if ($tenant === null) {
            throw new EntityNotFoundException('Tenant', $tenantId->value());
        }

        $now = $this->clock->now();
        $tenant->ensureOperationalAt($now);

        return $tenant->license()->statusAt($now);
    }
}
