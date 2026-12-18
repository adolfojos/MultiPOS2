<?php

declare(strict_types=1);

namespace MultiPOS\Application\Analytics\DTO;

use MultiPOS\Application\ExchangeRate\DTO\EffectiveRateDTO;
use MultiPOS\Domain\Analytics\ValueObject\DailyMetrics;
use MultiPOS\Domain\Analytics\ValueObject\InventoryValuation;

final readonly class DashboardSnapshotDTO
{
    /**
     * @param list<DailyMetrics> $recentDailySeries
     */
    public function __construct(
        public EffectiveRateDTO $effectiveRate,
        public DailyMetrics $today,
        public array $recentDailySeries,
        public InventoryValuation $inventoryValuation,
    ) {}
}
