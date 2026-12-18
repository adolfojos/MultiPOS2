<?php

declare(strict_types=1);

namespace MultiPOS\Application\Inventory\UseCase;

use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Application\Inventory\DTO\InventoryListItemDTO;
use MultiPOS\Application\Inventory\DTO\InventoryListResultDTO;
use MultiPOS\Application\Inventory\DTO\InventorySummaryDTO;
use MultiPOS\Application\Inventory\DTO\StockMovementDetailDTO;
use MultiPOS\Domain\Catalog\Contract\MasterProductRepositoryInterface;
use MultiPOS\Domain\Inventory\Contract\StockMovementRepositoryInterface;
use MultiPOS\Domain\Inventory\Contract\TenantProductRepositoryInterface;
use MultiPOS\Domain\Inventory\ValueObject\StockMovementType;
use MultiPOS\Domain\Sales\Contract\SaleRepositoryInterface;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Tenancy\Contract\UserRepositoryInterface;

final readonly class ListInventoryWithAuditUseCase
{
    public function __construct(
        private TenantProductRepositoryInterface $tenantProductRepository,
        private MasterProductRepositoryInterface $masterProductRepository,
        private StockMovementRepositoryInterface $stockMovementRepository,
        private UserRepositoryInterface $userRepository,
        private SaleRepositoryInterface $saleRepository,
        private GetEffectiveExchangeRateUseCase $getRateUseCase,
    ) {}

    public function execute(
        TenantId $tenantId,
        bool $onlyActive = false,
        string $stockStatus = 'all',
        ?string $search = null,
        int $limit = 200,
        int $offset = 0,
    ): InventoryListResultDTO {
        $rate = $this->getRateUseCase->execute($tenantId)->rate;
        $allProducts = $this->tenantProductRepository->findAllByTenant($tenantId, $onlyActive, $search, 2000, 0);
        $latestMovements = $this->stockMovementRepository->findLatestByTenant($tenantId);

        /** @var array<string, string> $userNames */
        $userNames = [];
        /** @var array<string, ?string> $saleInvoices */
        $saleInvoices = [];

        $totalCount = 0;
        $optimalCount = 0;
        $lowStockCount = 0;
        $outOfStockCount = 0;

        $statusNorm = strtolower(trim($stockStatus));
        $matched = [];

        foreach ($allProducts as $product) {
            $master = $product->masterProductId() !== null
                ? $this->masterProductRepository->findById($product->masterProductId())
                : null;
            $snapshot = $product->resolveSnapshot($master, $rate);

            ++$totalCount;
            $isOut = $snapshot->stockQuantity <= 0;
            $isLow = !$isOut && $snapshot->lowStock;
            $isOptimal = !$isOut && !$isLow;

            if ($isOut) {
                ++$outOfStockCount;
            } elseif ($isLow) {
                ++$lowStockCount;
            } else {
                ++$optimalCount;
            }

            $statusOk = match ($statusNorm) {
                '', 'all' => true,
                'low_stock' => $isLow || $isOut,
                'low_only' => $isLow,
                'out_of_stock' => $isOut,
                'optimal' => $isOptimal,
                default => true,
            };

            if (!$statusOk) {
                continue;
            }

            $rawMov = $latestMovements[$snapshot->tenantProductId->value] ?? null;
            $lastDetail = null;

            if ($rawMov !== null) {
                $uid = $rawMov->performedByUserId->value;

                if (!array_key_exists($uid, $userNames)) {
                    $u = $this->userRepository->findById($rawMov->performedByUserId);
                    $userNames[$uid] = $u !== null ? $u->fullName() : 'Usuario';
                }

                $invoiceNumber = null;

                if (
                    $rawMov->referenceId !== null
                    && in_array($rawMov->type, [StockMovementType::SALE, StockMovementType::VOID_RESTOCK], true)
                ) {
                    $refKey = $rawMov->referenceId->value;

                    if (!array_key_exists($refKey, $saleInvoices)) {
                        $sale = $this->saleRepository->findById($tenantId, $rawMov->referenceId);
                        $saleInvoices[$refKey] = $sale?->invoiceNumber();
                    }

                    $invoiceNumber = $saleInvoices[$refKey];
                }

                $lastDetail = new StockMovementDetailDTO(
                    movement: $rawMov,
                    performedByName: $userNames[$uid],
                    invoiceNumber: $invoiceNumber,
                );
            }

            $matched[] = new InventoryListItemDTO(
                snapshot: $snapshot,
                lastMovement: $lastDetail,
            );
        }

        $safeLimit = max(1, min(200, $limit));
        $safeOffset = max(0, $offset);

        return new InventoryListResultDTO(
            items: array_slice($matched, $safeOffset, $safeLimit),
            summary: new InventorySummaryDTO(
                totalCount: $totalCount,
                optimalCount: $optimalCount,
                lowStockCount: $lowStockCount,
                outOfStockCount: $outOfStockCount,
            ),
        );
    }
}
