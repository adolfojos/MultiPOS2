<?php

declare(strict_types=1);

namespace MultiPOS\Application\Catalog\UseCase;

use MultiPOS\Application\Catalog\DTO\ProposeMasterProductInput;
use MultiPOS\Domain\Catalog\Contract\MasterProductRepositoryInterface;
use MultiPOS\Domain\Catalog\Entity\MasterProduct;
use MultiPOS\Domain\Catalog\ValueObject\VerificationStatus;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Contract\UuidGeneratorInterface;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Barcode;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;

final readonly class ProposeMasterProductUseCase
{
    public function __construct(
        private MasterProductRepositoryInterface $masterProductRepository,
        private UuidGeneratorInterface $uuidGenerator,
        private ClockInterface $clock,
    ) {}

    public function execute(
        UserRole $actorRole,
        ProposeMasterProductInput $input,
        ?TenantId $actorTenantId = null,
    ): MasterProduct {
        $id = $this->uuidGenerator->generate();

        if ($input->internalWithoutEan) {
            $barcode = Barcode::internalFromUuid($id);
        } elseif ($input->barcode !== null) {
            $barcode = $input->barcode;
        } else {
            throw new InvalidValueException('Debe ingresar un codigo EAN/UPC valido o marcar el producto como "Sin EAN / Interno".');
        }

        if ($this->masterProductRepository->findByBarcode($barcode) !== null) {
            throw new InvalidValueException(
                sprintf('Ya existe un producto en el Catalogo Maestro con el codigo de barras "%s".', $barcode->value),
            );
        }

        $now = $this->clock->now();
        $isCurator = $actorRole->canCurateMasterCatalog();
        $status = $isCurator
            ? VerificationStatus::VERIFIED
            : VerificationStatus::PENDING;

        $product = new MasterProduct(
            id: $id,
            barcode: $barcode,
            name: $input->name,
            brand: $input->brand,
            unitOfMeasure: $input->unitOfMeasure,
            baseCategory: $input->baseCategory,
            imageUrl: $input->imageUrl,
            verificationStatus: $status,
            createdAt: $now,
            updatedAt: $now,
            shortDescription: $input->shortDescription,
            proposedByTenantId: $isCurator ? null : $actorTenantId,
            rejectionReason: null,
        );

        $this->masterProductRepository->save($product);

        return $product;
    }
}
