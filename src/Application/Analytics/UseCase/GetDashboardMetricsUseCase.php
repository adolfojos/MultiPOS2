<?php

declare(strict_types=1);

namespace MultiPOS\Application\Analytics\UseCase;

use MultiPOS\Application\Analytics\DTO\DashboardSnapshotDTO;
use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Domain\Analytics\Contract\AnalyticsRepositoryInterface;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\ValueObject\DateRange;
use MultiPOS\Domain\Shared\ValueObject\TenantId;

final readonly class GetDashboardMetricsUseCase
{
    public function __construct(
        private AnalyticsRepositoryInterface $analyticsRepository,
        private GetEffectiveExchangeRateUseCase $getRateUseCase,
        private ClockInterface $clock,
    ) {}

    public function execute(TenantId $tenantId, int $seriesDays = 7): DashboardSnapshotDTO
    {
        $now = $this->clock->now();
        $effectiveRate = $this->getRateUseCase->execute($tenantId);
        $today = $this->analyticsRepository->getDailyMetrics($tenantId, $now, $effectiveRate->rate);

        $from = $now->modify(sprintf('-%d days', max(1, $seriesDays - 1)))->setTime(0, 0, 0);
        $to = $now->setTime(23, 59, 59);
        $series = $this->analyticsRepository->getDailySeries($tenantId, new DateRange($from, $to), $effectiveRate->rate);
        $valuation = $this->analyticsRepository->getInventoryValuation($tenantId, $effectiveRate->rate);

        return new DashboardSnapshotDTO(
            effectiveRate: $effectiveRate,
            today: $today,
            recentDailySeries: $series,
            inventoryValuation: $valuation,
        );
    }
}
