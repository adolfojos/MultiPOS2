<?php

declare(strict_types=1);

namespace MultiPOS\Application\Inventory\UseCase;

use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Application\Inventory\DTO\CreateCustomProductInput;
use MultiPOS\Domain\Inventory\Contract\StockMovementRepositoryInterface;
use MultiPOS\Domain\Inventory\Contract\TenantProductRepositoryInterface;
use MultiPOS\Domain\Inventory\Entity\StockMovement;
use MultiPOS\Domain\Inventory\Entity\TenantProduct;
use MultiPOS\Domain\Inventory\ValueObject\ResolvedProductSnapshot;
use MultiPOS\Domain\Inventory\ValueObject\StockMovementType;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\TransactionManagerInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class CreateCustomTenantProductUseCase
{
    public function __construct(
        private TenantProductRepositoryInterface $tenantProductRepository,
        private StockMovementRepositoryInterface $stockMovementRepository,
        private GetEffectiveExchangeRateUseCase $getRateUseCase,
        private TransactionManagerInterface $tx,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    public function execute(TenantId $tenantId, Uuid $actorUserId, CreateCustomProductInput $input): ResolvedProductSnapshot
    {
        return $this->tx->transactional(function () use ($tenantId, $actorUserId, $input): ResolvedProductSnapshot {
            if ($this->tenantProductRepository->findBySku($tenantId, $input->localSku) !== null) {
                throw new InvalidValueException(sprintf('El SKU local "%s" ya existe en este comercio.', $input->localSku->value));
            }

            $now = $this->clock->now();
            $product = TenantProduct::createCustom(
                id: $this->uuidGenerator->generate(),
                tenantId: $tenantId,
                localSku: $input->localSku,
                customName: $input->customName,
                customBarcode: $input->customBarcode,
                customBrand: $input->customBrand,
                unitOfMeasure: $input->unitOfMeasure,
                customCategory: $input->customCategory,
                costUsd: $input->costUsd,
                profitMargin: $input->profitMargin,
                explicitSalePriceUsd: $input->explicitSalePriceUsd,
                initialStock: $input->initialStock,
                minStock: $input->minStock,
                now: $now,
                customDescription: $input->customDescription,
                customImageUrl: $input->customImageUrl,
                storageLocation: $input->storageLocation,
            );

            $this->tenantProductRepository->save($product);

            if ($input->initialStock > 0) {
                $this->stockMovementRepository->save(new StockMovement(
                    id: $this->uuidGenerator->generate(),
                    tenantId: $tenantId,
                    tenantProductId: $product->id(),
                    type: StockMovementType::INITIAL,
                    quantityDelta: $input->initialStock,
                    resultingStock: $input->initialStock,
                    referenceId: null,
                    performedByUserId: $actorUserId,
                    notes: 'Stock inicial de producto exclusivo del comercio',
                    createdAt: $now,
                ));
            }

            $rate = $this->getRateUseCase->execute($tenantId)->rate;

            return $product->resolveSnapshot(null, $rate);
        });
    }
}
