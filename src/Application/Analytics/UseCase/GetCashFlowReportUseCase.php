<?php

declare(strict_types=1);

namespace MultiPOS\Application\Analytics\UseCase;

use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Domain\Analytics\Contract\AnalyticsRepositoryInterface;
use MultiPOS\Domain\Analytics\ValueObject\CashFlowSummary;
use MultiPOS\Domain\Shared\ValueObject\DateRange;
use MultiPOS\Domain\Shared\ValueObject\TenantId;

final readonly class GetCashFlowReportUseCase
{
    public function __construct(
        private AnalyticsRepositoryInterface $analyticsRepository,
        private GetEffectiveExchangeRateUseCase $getRateUseCase,
    ) {}

    public function execute(TenantId $tenantId, DateRange $range): CashFlowSummary
    {
        $rate = $this->getRateUseCase->execute($tenantId)->rate;

        return $this->analyticsRepository->getCashFlowSummary($tenantId, $range, $rate);
    }
}
