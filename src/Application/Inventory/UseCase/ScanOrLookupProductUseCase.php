<?php

declare(strict_types=1);

namespace MultiPOS\Application\Inventory\UseCase;

use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Application\Inventory\DTO\BarcodeScanResultDTO;
use MultiPOS\Domain\Catalog\Contract\MasterProductRepositoryInterface;
use MultiPOS\Domain\Inventory\Contract\TenantProductRepositoryInterface;
use MultiPOS\Domain\Shared\ValueObject\Barcode;
use MultiPOS\Domain\Shared\ValueObject\TenantId;

final readonly class ScanOrLookupProductUseCase
{
    public function __construct(
        private TenantProductRepositoryInterface $tenantProductRepository,
        private MasterProductRepositoryInterface $masterProductRepository,
        private GetEffectiveExchangeRateUseCase $getRateUseCase,
    ) {}

    public function execute(TenantId $tenantId, Barcode $barcode): BarcodeScanResultDTO
    {
        $local = $this->tenantProductRepository->findByBarcode($tenantId, $barcode);

        if ($local !== null) {
            $master = $local->masterProductId() !== null
                ? $this->masterProductRepository->findById($local->masterProductId())
                : null;
            $rate = $this->getRateUseCase->execute($tenantId)->rate;

            return new BarcodeScanResultDTO(
                matchType: 'LOCAL_INVENTORY',
                localProduct: $local->resolveSnapshot($master, $rate),
                masterCandidate: null,
            );
        }

        $masterCandidate = $this->masterProductRepository->findByBarcode($barcode);

        if ($masterCandidate !== null) {
            return new BarcodeScanResultDTO(
                matchType: 'MASTER_CATALOG_CANDIDATE',
                localProduct: null,
                masterCandidate: $masterCandidate,
            );
        }

        return new BarcodeScanResultDTO(
            matchType: 'NOT_FOUND',
            localProduct: null,
            masterCandidate: null,
        );
    }
}
