<?php

declare(strict_types=1);

namespace MultiPOS\Application\Platform\DTO;

use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\ExchangeRate\Entity\ExchangeRateRecord;

final readonly class PlatformOverviewDTO
{
    /**
     * @param list<AuditLog> $recentAuditLogs
     */
    public function __construct(
        public int $totalTenants,
        public int $activeTenants,
        public int $trialTenants,
        public int $suspendedTenants,
        public int $activeLicenses,
        public int $expiringSoonLicenses,
        public int $expiredOrRevokedLicenses,
        public int $totalMasterProducts,
        public int $verifiedMasterProducts,
        public int $pendingMasterProducts,
        public int $rejectedMasterProducts,
        public ?ExchangeRateRecord $latestBcvRate,
        public array $recentAuditLogs,
    ) {}
}
