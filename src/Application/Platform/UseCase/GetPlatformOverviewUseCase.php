<?php

declare(strict_types=1);

namespace MultiPOS\Application\Platform\UseCase;

use MultiPOS\Application\Platform\DTO\PlatformOverviewDTO;
use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Catalog\Contract\MasterProductRepositoryInterface;
use MultiPOS\Domain\Catalog\ValueObject\VerificationStatus;
use MultiPOS\Domain\ExchangeRate\Contract\ExchangeRateRepositoryInterface;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;
use MultiPOS\Domain\Tenancy\ValueObject\LicenseStatus;
use MultiPOS\Domain\Tenancy\ValueObject\TenantStatus;

final readonly class GetPlatformOverviewUseCase
{
    public function __construct(
        private TenantRepositoryInterface $tenantRepository,
        private MasterProductRepositoryInterface $masterProductRepository,
        private ExchangeRateRepositoryInterface $rateRepository,
        private AuditLogRepositoryInterface $auditLogRepository,
        private ClockInterface $clock,
    ) {}

    public function execute(): PlatformOverviewDTO
    {
        $now = $this->clock->now();
        $soonThreshold = $now->modify('+15 days');

        $tenants = $this->tenantRepository->findAll();
        $activeTenants = 0;
        $trialTenants = 0;
        $suspendedTenants = 0;
        $activeLicenses = 0;
        $expiringSoonLicenses = 0;
        $expiredOrRevokedLicenses = 0;

        foreach ($tenants as $tenant) {
            match ($tenant->status()) {
                TenantStatus::ACTIVE => ++$activeTenants,
                TenantStatus::TRIAL => ++$trialTenants,
                TenantStatus::SUSPENDED => ++$suspendedTenants,
            };

            $licStatus = $tenant->license()->statusAt($now);

            if ($licStatus === LicenseStatus::ACTIVE) {
                ++$activeLicenses;

                if ($tenant->license()->expiresAt <= $soonThreshold) {
                    ++$expiringSoonLicenses;
                }
            } elseif ($licStatus === LicenseStatus::GRACE_PERIOD) {
                ++$expiringSoonLicenses;
            } else {
                ++$expiredOrRevokedLicenses;
            }
        }

        $masterProducts = $this->masterProductRepository->search(null, null, 1000, 0);
        $verified = 0;
        $pending = 0;
        $rejected = 0;

        foreach ($masterProducts as $product) {
            match ($product->verificationStatus()) {
                VerificationStatus::VERIFIED => ++$verified,
                VerificationStatus::PENDING => ++$pending,
                VerificationStatus::REJECTED => ++$rejected,
            };
        }

        return new PlatformOverviewDTO(
            totalTenants: count($tenants),
            activeTenants: $activeTenants,
            trialTenants: $trialTenants,
            suspendedTenants: $suspendedTenants,
            activeLicenses: $activeLicenses,
            expiringSoonLicenses: $expiringSoonLicenses,
            expiredOrRevokedLicenses: $expiredOrRevokedLicenses,
            totalMasterProducts: count($masterProducts),
            verifiedMasterProducts: $verified,
            pendingMasterProducts: $pending,
            rejectedMasterProducts: $rejected,
            latestBcvRate: $this->rateRepository->findLatestGlobalBcv(),
            recentAuditLogs: $this->auditLogRepository->findGlobal(15, 0),
        );
    }
}
