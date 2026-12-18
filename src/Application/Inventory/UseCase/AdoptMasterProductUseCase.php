<?php

declare(strict_types=1);

namespace MultiPOS\Application\Inventory\UseCase;

use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Application\Inventory\DTO\AdoptMasterProductInput;
use MultiPOS\Domain\Catalog\Contract\MasterProductRepositoryInterface;
use MultiPOS\Domain\Inventory\Contract\StockMovementRepositoryInterface;
use MultiPOS\Domain\Inventory\Contract\TenantProductRepositoryInterface;
use MultiPOS\Domain\Inventory\Entity\StockMovement;
use MultiPOS\Domain\Inventory\Entity\TenantProduct;
use MultiPOS\Domain\Inventory\ValueObject\ResolvedProductSnapshot;
use MultiPOS\Domain\Inventory\ValueObject\StockMovementType;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\TransactionManagerInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class AdoptMasterProductUseCase
{
    public function __construct(
        private MasterProductRepositoryInterface $masterProductRepository,
        private TenantProductRepositoryInterface $tenantProductRepository,
        private StockMovementRepositoryInterface $stockMovementRepository,
        private GetEffectiveExchangeRateUseCase $getRateUseCase,
        private TransactionManagerInterface $tx,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    public function execute(TenantId $tenantId, Uuid $actorUserId, AdoptMasterProductInput $input): ResolvedProductSnapshot
    {
        return $this->tx->transactional(function () use ($tenantId, $actorUserId, $input): ResolvedProductSnapshot {
            $master = $this->masterProductRepository->findById($input->masterProductId);

            if ($master === null) {
                throw new EntityNotFoundException('MasterProduct', $input->masterProductId->value);
            }

            if ($this->tenantProductRepository->findByMasterProductId($tenantId, $master->id()) !== null) {
                throw new InvalidValueException('Este producto del Catalogo Maestro ya esta incorporado en su inventario local.');
            }

            if ($this->tenantProductRepository->findBySku($tenantId, $input->localSku) !== null) {
                throw new InvalidValueException(sprintf('El SKU local "%s" ya existe en este comercio.', $input->localSku->value));
            }

            $now = $this->clock->now();
            $tenantProduct = TenantProduct::adoptFromMaster(
                id: $this->uuidGenerator->generate(),
                tenantId: $tenantId,
                masterProduct: $master,
                localSku: $input->localSku,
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

            $this->tenantProductRepository->save($tenantProduct);

            if ($input->initialStock > 0) {
                $this->stockMovementRepository->save(new StockMovement(
                    id: $this->uuidGenerator->generate(),
                    tenantId: $tenantId,
                    tenantProductId: $tenantProduct->id(),
                    type: StockMovementType::INITIAL,
                    quantityDelta: $input->initialStock,
                    resultingStock: $input->initialStock,
                    referenceId: $master->id(),
                    performedByUserId: $actorUserId,
                    notes: 'Stock inicial al adoptar producto del Catalogo Maestro',
                    createdAt: $now,
                ));
            }

            $rate = $this->getRateUseCase->execute($tenantId)->rate;

            return $tenantProduct->resolveSnapshot($master, $rate);
        });
    }
}
