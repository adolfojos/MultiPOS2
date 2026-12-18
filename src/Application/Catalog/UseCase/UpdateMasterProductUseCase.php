<?php

declare(strict_types=1);

namespace MultiPOS\Application\Catalog\UseCase;

use MultiPOS\Domain\Analytics\Contract\AuditLogRepositoryInterface;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\Catalog\Contract\MasterProductRepositoryInterface;
use MultiPOS\Domain\Catalog\Entity\MasterProduct;
use MultiPOS\Domain\Catalog\ValueObject\UnitOfMeasure;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\Exception\AuthorizationException;
use MultiPOS\Domain\Shared\Exception\EntityNotFoundException;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Barcode;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;

final readonly class UpdateMasterProductUseCase
{
    public function __construct(
        private MasterProductRepositoryInterface $masterProductRepository,
        private AuditLogRepositoryInterface $auditLogRepository,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    public function execute(
        UserRole $actorRole,
        Uuid $actorUserId,
        Uuid $masterProductId,
        string $name,
        string $brand,
        UnitOfMeasure $unitOfMeasure,
        string $baseCategory,
        ?string $imageUrl,
        ?string $shortDescription = null,
        ?Barcode $newBarcode = null,
    ): MasterProduct {
        if (!$actorRole->canCurateMasterCatalog()) {
            throw new AuthorizationException('Solo un SUPER_ADMIN puede editar productos del Catalogo Maestro.');
        }

        $product = $this->masterProductRepository->findById($masterProductId);

        if ($product === null) {
            throw new EntityNotFoundException('MasterProduct', $masterProductId->value);
        }

        if ($newBarcode !== null && !$newBarcode->equals($product->barcode())) {
            $conflict = $this->masterProductRepository->findByBarcode($newBarcode);

            if ($conflict !== null && !$conflict->id()->equals($product->id())) {
                throw new InvalidValueException(
                    sprintf('El codigo de barras "%s" ya pertenece a otro producto del Catalogo Maestro.', $newBarcode->value),
                );
            }
        }

        $now = $this->clock->now();
        $product->updateDetails(
            name: $name,
            brand: $brand,
            unitOfMeasure: $unitOfMeasure,
            baseCategory: $baseCategory,
            imageUrl: $imageUrl,
            at: $now,
            shortDescription: $shortDescription,
            barcode: $newBarcode,
        );
        $this->masterProductRepository->save($product);

        $this->auditLogRepository->append(new AuditLog(
            id: $this->uuidGenerator->generate(),
            tenantId: null,
            actorUserId: $actorUserId,
            action: 'MASTER_PRODUCT_UPDATED',
            entityType: 'MasterProduct',
            entityId: $product->id()->value,
            metadata: [
                'barcode' => $product->barcode()->value,
                'name' => $product->name(),
            ],
            occurredAt: $now,
        ));

        return $product;
    }
}
