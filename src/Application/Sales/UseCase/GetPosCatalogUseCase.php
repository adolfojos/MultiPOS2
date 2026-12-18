<?php

declare(strict_types=1);

namespace MultiPOS\Application\Sales\UseCase;

use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Domain\Catalog\Contract\MasterProductRepositoryInterface;
use MultiPOS\Domain\Inventory\Contract\TenantProductRepositoryInterface;
use MultiPOS\Domain\Inventory\ValueObject\ResolvedProductSnapshot;
use MultiPOS\Domain\Sales\Contract\SaleRepositoryInterface;
use MultiPOS\Domain\Shared\ValueObject\TenantId;

final readonly class GetPosCatalogUseCase
{
    public function __construct(
        private TenantProductRepositoryInterface $tenantProductRepository,
        private MasterProductRepositoryInterface $masterProductRepository,
        private SaleRepositoryInterface $saleRepository,
        private GetEffectiveExchangeRateUseCase $getRateUseCase,
    ) {}

    /**
     * Prioriza los productos mas vendidos del comercio para agilizar el Punto de Venta.
     *
     * @return list<ResolvedProductSnapshot>
     */
    public function execute(TenantId $tenantId, ?string $search = null, int $limit = 60): array
    {
        $rate = $this->getRateUseCase->execute($tenantId)->rate;
        $activeProducts = $this->tenantProductRepository->findAllByTenant($tenantId, true, $search, $limit, 0);
        $topSellingIds = $this->saleRepository->findTopSellingProductIds($tenantId, 30, $limit);

        /** @var array<string, int> $priorityMap */
        $priorityMap = [];

        foreach ($topSellingIds as $index => $uuid) {
            $priorityMap[$uuid->value] = $index;
        }

        usort(
            $activeProducts,
            static function ($a, $b) use ($priorityMap): int {
                $rankA = $priorityMap[$a->id()->value] ?? PHP_INT_MAX;
                $rankB = $priorityMap[$b->id()->value] ?? PHP_INT_MAX;

                return $rankA <=> $rankB;
            },
        );

        $snapshots = [];

        foreach ($activeProducts as $product) {
            $master = $product->masterProductId() !== null
                ? $this->masterProductRepository->findById($product->masterProductId())
                : null;
            $snapshots[] = $product->resolveSnapshot($master, $rate);
        }

        return $snapshots;
    }
}
