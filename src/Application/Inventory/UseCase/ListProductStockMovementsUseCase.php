<?php

declare(strict_types=1);

namespace MultiPOS\Application\Inventory\UseCase;

use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Application\Inventory\DTO\ProductKardexResultDTO;
use MultiPOS\Application\Inventory\DTO\StockMovementDetailDTO;
use MultiPOS\Domain\Catalog\Contract\MasterProductRepositoryInterface;
use MultiPOS\Domain\Inventory\Contract\StockMovementRepositoryInterface;
use MultiPOS\Domain\Inventory\Contract\TenantProductRepositoryInterface;
use MultiPOS\Domain\Inventory\ValueObject\StockMovementType;
use MultiPOS\Domain\Sales\Contract\SaleRepositoryInterface;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\ValueObject\DateRange;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Contract\UserRepositoryInterface;

final readonly class ListProductStockMovementsUseCase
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
        Uuid $tenantProductId,
        ?StockMovementType $type = null,
        ?DateRange $range = null,
        int $limit = 100,
    ): ProductKardexResultDTO {
        $product = $this->tenantProductRepository->findById($tenantId, $tenantProductId);

        if ($product === null) {
            throw new EntityNotFoundException('TenantProduct', $tenantProductId->value);
        }

        $master = $product->masterProductId() !== null
            ? $this->masterProductRepository->findById($product->masterProductId())
            : null;
        $rate = $this->getRateUseCase->execute($tenantId)->rate;
        $snapshot = $product->resolveSnapshot($master, $rate);

        $movements = $this->stockMovementRepository->findByProduct($tenantId, $tenantProductId, $limit, $type, $range);

        /** @var array<string, string> $userNames */
        $userNames = [];
        /** @var array<string, ?string> $saleInvoices */
        $saleInvoices = [];

        $details = [];

        foreach ($movements as $mov) {
            $uid = $mov->performedByUserId->value;

            if (!array_key_exists($uid, $userNames)) {
                $u = $this->userRepository->findById($mov->performedByUserId);
                $userNames[$uid] = $u !== null ? $u->fullName() : 'Usuario';
            }

            $invoiceNumber = null;

            if (
                $mov->referenceId !== null
                && in_array($mov->type, [StockMovementType::SALE, StockMovementType::VOID_RESTOCK], true)
            ) {
                $refKey = $mov->referenceId->value;

                if (!array_key_exists($refKey, $saleInvoices)) {
                    $sale = $this->saleRepository->findById($tenantId, $mov->referenceId);
                    $saleInvoices[$refKey] = $sale?->invoiceNumber();
                }

                $invoiceNumber = $saleInvoices[$refKey];
            }

            $details[] = new StockMovementDetailDTO(
                movement: $mov,
                performedByName: $userNames[$uid],
                invoiceNumber: $invoiceNumber,
            );
        }

        return new ProductKardexResultDTO(
            snapshot: $snapshot,
            movements: $details,
        );
    }
}
