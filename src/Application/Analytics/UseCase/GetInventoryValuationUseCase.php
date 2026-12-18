<?php

declare(strict_types=1);

namespace MultiPOS\Application\Analytics\UseCase;

use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Domain\Analytics\Contract\AnalyticsRepositoryInterface;
use MultiPOS\Domain\Analytics\ValueObject\InventoryValuation;
use MultiPOS\Domain\Shared\ValueObject\TenantId;

final readonly class GetInventoryValuationUseCase
{
    public function __construct(
        private AnalyticsRepositoryInterface $analyticsRepository,
        private GetEffectiveExchangeRateUseCase $getRateUseCase,
    ) {}

    public function execute(TenantId $tenantId): InventoryValuation
    {
        $rate = $this->getRateUseCase->execute($tenantId)->rate;

        return $this->analyticsRepository->getInventoryValuation($tenantId, $rate);
    }
}
