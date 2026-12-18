<?php

declare(strict_types=1);

namespace MultiPOS\Application\Inventory\UseCase;

use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Application\Inventory\DTO\UpdateTenantProductInput;
use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\Catalog\Contract\MasterProductRepositoryInterface;
use MultiPOS\Domain\Inventory\Contract\StockMovementRepositoryInterface;
use MultiPOS\Domain\Inventory\Contract\TenantProductRepositoryInterface;
use MultiPOS\Domain\Inventory\Entity\StockMovement;
use MultiPOS\Domain\Inventory\ValueObject\ResolvedProductSnapshot;
use MultiPOS\Domain\Inventory\ValueObject\StockMovementType;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\TransactionManagerInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class UpdateTenantProductUseCase
{
    public function __construct(
        private TenantProductRepositoryInterface $tenantProductRepository,
        private MasterProductRepositoryInterface $masterProductRepository,
        private StockMovementRepositoryInterface $stockMovementRepository,
        private AuditLogRepositoryInterface $auditLogRepository,
        private GetEffectiveExchangeRateUseCase $getRateUseCase,
        private TransactionManagerInterface $tx,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    public function execute(
        TenantId $tenantId,
        Uuid $tenantProductId,
        Uuid $actorUserId,
        UpdateTenantProductInput $input,
    ): ResolvedProductSnapshot {
        return $this->tx->transactional(function () use ($tenantId, $tenantProductId, $actorUserId, $input): ResolvedProductSnapshot {
            $product = $this->tenantProductRepository->findById($tenantId, $tenantProductId);

            if ($product === null) {
                throw new EntityNotFoundException('TenantProduct', $tenantProductId->value);
            }

            $now = $this->clock->now();
            $effectiveCost = $input->costUsd ?? $product->costUsd();

            if ($input->salePriceUsd !== null) {
                $product->updatePricingBySalePrice($effectiveCost, $input->salePriceUsd, $now);
            } elseif ($input->costUsd !== null || $input->profitMargin !== null) {
                $product->updatePricingByMargin(
                    $effectiveCost,
                    $input->profitMargin ?? $product->profitMargin(),
                    $now,
                );
            }

            if ($input->stockQuantity !== null && $input->stockQuantity !== $product->stockQuantity()) {
                $previousStock = $product->stockQuantity();
                $delta = $input->stockQuantity - $previousStock;
                $trimmedNotes = trim($input->notes);

                if ($trimmedNotes === '') {
                    throw new InvalidValueException('Debe indicar un motivo u observacion para el ajuste de stock.');
                }

                $effectiveType = $this->resolveMovementType($input->movementType, $delta);
                $product->adjustStock($input->stockQuantity, $now);

                $this->stockMovementRepository->save(new StockMovement(
                    id: $this->uuidGenerator->generate(),
                    tenantId: $tenantId,
                    tenantProductId: $product->id(),
                    type: $effectiveType,
                    quantityDelta: $delta,
                    resultingStock: $product->stockQuantity(),
                    referenceId: null,
                    performedByUserId: $actorUserId,
                    notes: $trimmedNotes,
                    createdAt: $now,
                ));

                $this->auditLogRepository->append(new AuditLog(
                    id: $this->uuidGenerator->generate(),
                    tenantId: $tenantId,
                    actorUserId: $actorUserId,
                    action: 'INVENTORY_STOCK_ADJUSTED',
                    entityType: 'TenantProduct',
                    entityId: $product->id()->value,
                    metadata: [
                        'local_sku' => $product->localSku()->value,
                        'movement_type' => $effectiveType->value,
                        'previous_stock' => $previousStock,
                        'quantity_delta' => $delta,
                        'resulting_stock' => $product->stockQuantity(),
                        'notes' => $trimmedNotes,
                    ],
                    occurredAt: $now,
                ));
            }

            if ($input->minStockQuantity !== null) {
                $product->updateMinStock($input->minStockQuantity, $now);
            }

            if ($input->active !== null) {
                $product->setActive($input->active, $now);
            }

            if (
                $input->hasDescription
                || $input->hasImageUrl
                || $input->hasStorageLocation
                || $input->hasCategory
                || $input->hasBrand
                || $input->customUnitOfMeasure !== null
            ) {
                $product->updatePresentation(
                    hasDescription: $input->hasDescription,
                    customDescription: $input->customDescription,
                    hasImageUrl: $input->hasImageUrl,
                    customImageUrl: $input->customImageUrl,
                    hasStorageLocation: $input->hasStorageLocation,
                    storageLocation: $input->storageLocation,
                    hasCategory: $input->hasCategory,
                    customCategory: $input->customCategory,
                    hasBrand: $input->hasBrand,
                    customBrand: $input->customBrand,
                    customUnitOfMeasure: $input->customUnitOfMeasure,
                    at: $now,
                );
            }

            $this->tenantProductRepository->save($product);

            $master = $product->masterProductId() !== null
                ? $this->masterProductRepository->findById($product->masterProductId())
                : null;
            $rate = $this->getRateUseCase->execute($tenantId)->rate;

            return $product->resolveSnapshot($master, $rate);
        });
    }

    private function resolveMovementType(?StockMovementType $requested, int $delta): StockMovementType
    {
        if ($requested === null) {
            return StockMovementType::ADJUSTMENT;
        }

        if ($requested === StockMovementType::PURCHASE && $delta <= 0) {
            throw new InvalidValueException('Una entrada o reposicion de stock debe incrementar las existencias.');
        }

        if ($requested === StockMovementType::MANUAL_OUT && $delta >= 0) {
            throw new InvalidValueException('Una salida o merma de stock debe descontar existencias.');
        }

        if (!in_array($requested, [StockMovementType::PURCHASE, StockMovementType::MANUAL_OUT, StockMovementType::ADJUSTMENT], true)) {
            throw new InvalidValueException(sprintf('Tipo de movimiento no permitido para ajuste manual: "%s".', $requested->value));
        }

        return $requested;
    }
}
