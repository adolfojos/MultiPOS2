<?php

declare(strict_types=1);

namespace MultiPOS\Application\Inventory\UseCase;

use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Domain\Catalog\Contract\MasterProductRepositoryInterface;
use MultiPOS\Domain\Inventory\Contract\TenantProductRepositoryInterface;
use MultiPOS\Domain\Inventory\ValueObject\ResolvedProductSnapshot;
use MultiPOS\Domain\Shared\ValueObject\TenantId;

final readonly class ListTenantInventoryUseCase
{
    public function __construct(
        private TenantProductRepositoryInterface $tenantProductRepository,
        private MasterProductRepositoryInterface $masterProductRepository,
        private GetEffectiveExchangeRateUseCase $getRateUseCase,
    ) {}

    /**
     * @return list<ResolvedProductSnapshot>
     */
    public function execute(
        TenantId $tenantId,
        bool $onlyActive = false,
        bool $onlyLowStock = false,
        ?string $search = null,
        int $limit = 100,
        int $offset = 0,
    ): array {
        $rate = $this->getRateUseCase->execute($tenantId)->rate;
        $products = $onlyLowStock
            ? $this->tenantProductRepository->findLowStockByTenant($tenantId)
            : $this->tenantProductRepository->findAllByTenant($tenantId, $onlyActive, $search, $limit, $offset);

        $snapshots = [];

        foreach ($products as $product) {
            $master = $product->masterProductId() !== null
                ? $this->masterProductRepository->findById($product->masterProductId())
                : null;
            $snapshots[] = $product->resolveSnapshot($master, $rate);
        }

        return $snapshots;
    }
}
