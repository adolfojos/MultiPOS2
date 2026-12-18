<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Analytics\Contract;

use DateTimeImmutable;
use MultiPOS\Domain\Analytics\ValueObject\CashFlowSummary;
use MultiPOS\Domain\Analytics\ValueObject\DailyMetrics;
use MultiPOS\Domain\Analytics\ValueObject\InventoryValuation;
use MultiPOS\Domain\Shared\ValueObject\DateRange;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\TenantId;

interface AnalyticsRepositoryInterface
{
    public function getDailyMetrics(TenantId $tenantId, DateTimeImmutable $date, ExchangeRate $currentRate): DailyMetrics;

    /**
     * @return list<DailyMetrics>
     */
    public function getDailySeries(TenantId $tenantId, DateRange $range, ExchangeRate $currentRate): array;

    public function getCashFlowSummary(TenantId $tenantId, DateRange $range, ExchangeRate $currentRate): CashFlowSummary;

    public function getInventoryValuation(TenantId $tenantId, ExchangeRate $currentRate): InventoryValuation;
}
