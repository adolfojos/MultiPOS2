<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Inventory\Entity;

use DateTimeImmutable;
use MultiPOS\Domain\Catalog\Entity\MasterProduct;
use MultiPOS\Domain\Catalog\ValueObject\UnitOfMeasure;
use MultiPOS\Domain\Inventory\ValueObject\ResolvedProductSnapshot;
use MultiPOS\Domain\Shared\Exception\DomainException;
use MultiPOS\Domain\Shared\Exception\InsufficientStockException;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Barcode;
use MultiPOS\Domain\Shared\ValueObject\BimonetaryAmount;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\Percentage;
use MultiPOS\Domain\Shared\ValueObject\Sku;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final class TenantProduct
{
    private ?string $customName;

    private ?string $customBrand;

    private ?string $customCategory;

    private ?string $customDescription;

    private ?string $customImageUrl;

    private ?string $storageLocation;

    public function __construct(
        private readonly Uuid $id,
        private readonly TenantId $tenantId,
        private readonly ?Uuid $masterProductId,
        private Sku $localSku,
        ?string $customName,
        private ?Barcode $customBarcode,
        ?string $customBrand,
        private ?UnitOfMeasure $customUnitOfMeasure,
        ?string $customCategory,
        private Money $costUsd,
        private Percentage $profitMargin,
        private Money $salePriceUsd,
        private int $stockQuantity,
        private int $minStockQuantity,
        private bool $active,
        private readonly DateTimeImmutable $createdAt,
        private DateTimeImmutable $updatedAt,
        ?string $customDescription = null,
        ?string $customImageUrl = null,
        ?string $storageLocation = null,
    ) {
        $this->customName = $customName !== null && trim($customName) !== '' ? trim($customName) : null;
        $this->customBrand = $customBrand !== null && trim($customBrand) !== '' ? trim($customBrand) : null;
        $this->customCategory = $customCategory !== null && trim($customCategory) !== '' ? trim($customCategory) : null;
        $this->customDescription = self::normalizeOptionalText($customDescription, 180, 'La descripcion corta');
        $this->customImageUrl = self::normalizeOptionalText($customImageUrl, 255, 'La URL de imagen');
        $this->storageLocation = self::normalizeOptionalText($storageLocation, 80, 'La ubicacion o almacen');

        if ($this->masterProductId === null && $this->customName === null) {
            throw new InvalidValueException(
                'Un producto exclusivo de comercio (sin masterProductId) requiere un nombre local obligatorio.',
            );
        }

        self::assertUsdNonNegative($this->costUsd, 'costo');
        self::assertUsdNonNegative($this->salePriceUsd, 'precio de venta');

        if ($this->stockQuantity < 0) {
            throw new InvalidValueException('El stock actual no puede ser negativo.');
        }

        if ($this->minStockQuantity < 0) {
            throw new InvalidValueException('El stock minimo no puede ser negativo.');
        }
    }

    public static function adoptFromMaster(
        Uuid $id,
        TenantId $tenantId,
        MasterProduct $masterProduct,
        Sku $localSku,
        Money $costUsd,
        Percentage $profitMargin,
        ?Money $explicitSalePriceUsd,
        int $initialStock,
        int $minStock,
        DateTimeImmutable $now,
        ?string $customDescription = null,
        ?string $customImageUrl = null,
        ?string $storageLocation = null,
    ): self {
        self::assertUsdNonNegative($costUsd, 'costo');

        if ($explicitSalePriceUsd !== null) {
            self::assertUsdNonNegative($explicitSalePriceUsd, 'precio de venta');
            $salePriceUsd = $explicitSalePriceUsd;
            $effectiveMargin = self::calculateMarginPercentage($costUsd, $salePriceUsd);
        } else {
            $salePriceUsd = $costUsd->applyMargin($profitMargin);
            $effectiveMargin = $profitMargin;
        }

        return new self(
            id: $id,
            tenantId: $tenantId,
            masterProductId: $masterProduct->id(),
            localSku: $localSku,
            customName: null,
            customBarcode: null,
            customBrand: null,
            customUnitOfMeasure: null,
            customCategory: null,
            costUsd: $costUsd,
            profitMargin: $effectiveMargin,
            salePriceUsd: $salePriceUsd,
            stockQuantity: $initialStock,
            minStockQuantity: $minStock,
            active: true,
            createdAt: $now,
            updatedAt: $now,
            customDescription: $customDescription,
            customImageUrl: $customImageUrl,
            storageLocation: $storageLocation,
        );
    }

    public static function createCustom(
        Uuid $id,
        TenantId $tenantId,
        Sku $localSku,
        string $customName,
        ?Barcode $customBarcode,
        ?string $customBrand,
        UnitOfMeasure $unitOfMeasure,
        ?string $customCategory,
        Money $costUsd,
        Percentage $profitMargin,
        ?Money $explicitSalePriceUsd,
        int $initialStock,
        int $minStock,
        DateTimeImmutable $now,
        ?string $customDescription = null,
        ?string $customImageUrl = null,
        ?string $storageLocation = null,
    ): self {
        self::assertUsdNonNegative($costUsd, 'costo');

        if ($explicitSalePriceUsd !== null) {
            self::assertUsdNonNegative($explicitSalePriceUsd, 'precio de venta');
            $salePriceUsd = $explicitSalePriceUsd;
            $effectiveMargin = self::calculateMarginPercentage($costUsd, $salePriceUsd);
        } else {
            $salePriceUsd = $costUsd->applyMargin($profitMargin);
            $effectiveMargin = $profitMargin;
        }

        return new self(
            id: $id,
            tenantId: $tenantId,
            masterProductId: null,
            localSku: $localSku,
            customName: $customName,
            customBarcode: $customBarcode,
            customBrand: $customBrand,
            customUnitOfMeasure: $unitOfMeasure,
            customCategory: $customCategory,
            costUsd: $costUsd,
            profitMargin: $effectiveMargin,
            salePriceUsd: $salePriceUsd,
            stockQuantity: $initialStock,
            minStockQuantity: $minStock,
            active: true,
            createdAt: $now,
            updatedAt: $now,
            customDescription: $customDescription,
            customImageUrl: $customImageUrl,
            storageLocation: $storageLocation,
        );
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function tenantId(): TenantId
    {
        return $this->tenantId;
    }

    public function masterProductId(): ?Uuid
    {
        return $this->masterProductId;
    }

    public function isCustomProduct(): bool
    {
        return $this->masterProductId === null;
    }

    public function localSku(): Sku
    {
        return $this->localSku;
    }

    public function customName(): ?string
    {
        return $this->customName;
    }

    public function customBarcode(): ?Barcode
    {
        return $this->customBarcode;
    }

    public function customBrand(): ?string
    {
        return $this->customBrand;
    }

    public function customUnitOfMeasure(): ?UnitOfMeasure
    {
        return $this->customUnitOfMeasure;
    }

    public function customCategory(): ?string
    {
        return $this->customCategory;
    }

    public function customDescription(): ?string
    {
        return $this->customDescription;
    }

    public function customImageUrl(): ?string
    {
        return $this->customImageUrl;
    }

    public function storageLocation(): ?string
    {
        return $this->storageLocation;
    }

    public function costUsd(): Money
    {
        return $this->costUsd;
    }

    public function profitMargin(): Percentage
    {
        return $this->profitMargin;
    }

    public function salePriceUsd(): Money
    {
        return $this->salePriceUsd;
    }

    public function stockQuantity(): int
    {
        return $this->stockQuantity;
    }

    public function minStockQuantity(): int
    {
        return $this->minStockQuantity;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function isLowStock(): bool
    {
        return $this->stockQuantity <= $this->minStockQuantity;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function deductStock(int $quantity, DateTimeImmutable $at): void
    {
        if (!$this->active) {
            throw new DomainException(
                sprintf('No se puede vender el producto inactivo con SKU "%s".', $this->localSku->value),
                'INACTIVE_PRODUCT',
            );
        }

        if ($quantity <= 0) {
            throw new InvalidValueException('La cantidad a descontar debe ser mayor a cero.');
        }

        if ($quantity > $this->stockQuantity) {
            throw new InsufficientStockException($this->localSku->value, $quantity, $this->stockQuantity);
        }

        $this->stockQuantity -= $quantity;
        $this->updatedAt = $at;
    }

    public function restock(int $quantity, DateTimeImmutable $at): void
    {
        if ($quantity <= 0) {
            throw new InvalidValueException('La cantidad a reponer debe ser mayor a cero.');
        }

        $this->stockQuantity += $quantity;
        $this->updatedAt = $at;
    }

    public function adjustStock(int $newQuantity, DateTimeImmutable $at): void
    {
        if ($newQuantity < 0) {
            throw new InvalidValueException('El stock ajustado no puede ser negativo.');
        }

        $this->stockQuantity = $newQuantity;
        $this->updatedAt = $at;
    }

    public function updatePricingByMargin(Money $newCostUsd, Percentage $newMargin, DateTimeImmutable $at): void
    {
        self::assertUsdNonNegative($newCostUsd, 'costo');

        $this->costUsd = $newCostUsd;
        $this->profitMargin = $newMargin;
        $this->salePriceUsd = $newCostUsd->applyMargin($newMargin);
        $this->updatedAt = $at;
    }

    public function updatePricingBySalePrice(Money $newCostUsd, Money $newSalePriceUsd, DateTimeImmutable $at): void
    {
        self::assertUsdNonNegative($newCostUsd, 'costo');
        self::assertUsdNonNegative($newSalePriceUsd, 'precio de venta');

        $this->costUsd = $newCostUsd;
        $this->salePriceUsd = $newSalePriceUsd;
        $this->profitMargin = self::calculateMarginPercentage($newCostUsd, $newSalePriceUsd);
        $this->updatedAt = $at;
    }

    public function updateMinStock(int $minStockQuantity, DateTimeImmutable $at): void
    {
        if ($minStockQuantity < 0) {
            throw new InvalidValueException('El stock minimo no puede ser negativo.');
        }

        $this->minStockQuantity = $minStockQuantity;
        $this->updatedAt = $at;
    }

    public function setActive(bool $active, DateTimeImmutable $at): void
    {
        $this->active = $active;
        $this->updatedAt = $at;
    }

    public function updatePresentation(
        bool $hasDescription,
        ?string $customDescription,
        bool $hasImageUrl,
        ?string $customImageUrl,
        bool $hasStorageLocation,
        ?string $storageLocation,
        bool $hasCategory,
        ?string $customCategory,
        bool $hasBrand,
        ?string $customBrand,
        ?UnitOfMeasure $customUnitOfMeasure,
        DateTimeImmutable $at,
        bool $hasName = false,
        ?string $customName = null,
    ): void {
        if ($hasName && $this->isCustomProduct()) {
            $trimmedName = $customName !== null ? trim($customName) : '';

            if ($trimmedName !== '') {
                $this->customName = $trimmedName;
            }
        }

        if ($hasDescription) {
            $this->customDescription = self::normalizeOptionalText($customDescription, 180, 'La descripcion corta');
        }

        if ($hasImageUrl) {
            $this->customImageUrl = self::normalizeOptionalText($customImageUrl, 255, 'La URL de imagen');
        }

        if ($hasStorageLocation) {
            $this->storageLocation = self::normalizeOptionalText($storageLocation, 80, 'La ubicacion o almacen');
        }

        if ($hasCategory) {
            $this->customCategory = self::normalizeOptionalText($customCategory, 100, 'La categoria');
        }

        if ($hasBrand) {
            $this->customBrand = self::normalizeOptionalText($customBrand, 120, 'La marca');
        }

        if ($customUnitOfMeasure !== null) {
            $this->customUnitOfMeasure = $customUnitOfMeasure;
        }

        $this->updatedAt = $at;
    }

    public function projectSalePrice(ExchangeRate $rate): BimonetaryAmount
    {
        return BimonetaryAmount::fromUsd($this->salePriceUsd, $rate);
    }

    public function projectCost(ExchangeRate $rate): BimonetaryAmount
    {
        return BimonetaryAmount::fromUsd($this->costUsd, $rate);
    }

    public function resolveSnapshot(?MasterProduct $masterProduct, ExchangeRate $rate): ResolvedProductSnapshot
    {
        if ($this->masterProductId !== null && $masterProduct !== null && !$this->masterProductId->equals($masterProduct->id())) {
            throw new InvalidValueException('El MasterProduct proporcionado no coincide con masterProductId del TenantProduct.');
        }

        $resolvedName = $this->customName ?? $masterProduct?->name() ?? $this->localSku->value;
        $resolvedBarcode = $this->customBarcode ?? $masterProduct?->barcode();
        $resolvedBrand = $this->customBrand ?? $masterProduct?->brand();
        $resolvedUnit = $this->customUnitOfMeasure ?? $masterProduct?->unitOfMeasure() ?? UnitOfMeasure::UNIT;
        $resolvedCategory = $this->customCategory ?? $masterProduct?->baseCategory();
        $resolvedImage = $this->customImageUrl ?? $masterProduct?->imageUrl();
        $resolvedDescription = $this->customDescription ?? $masterProduct?->shortDescription();

        return new ResolvedProductSnapshot(
            tenantProductId: $this->id,
            tenantId: $this->tenantId,
            masterProductId: $this->masterProductId,
            localSku: $this->localSku,
            barcode: $resolvedBarcode,
            name: $resolvedName,
            brand: $resolvedBrand,
            unitOfMeasure: $resolvedUnit,
            category: $resolvedCategory,
            imageUrl: $resolvedImage,
            cost: $this->projectCost($rate),
            profitMargin: $this->profitMargin,
            salePrice: $this->projectSalePrice($rate),
            stockQuantity: $this->stockQuantity,
            minStockQuantity: $this->minStockQuantity,
            lowStock: $this->isLowStock(),
            active: $this->active,
            isCustomProduct: $this->isCustomProduct(),
            description: $resolvedDescription,
            storageLocation: $this->storageLocation,
        );
    }

    private static function normalizeOptionalText(?string $value, int $maxLength, string $label): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        if (mb_strlen($trimmed) > $maxLength) {
            throw new InvalidValueException(sprintf('%s no puede exceder %d caracteres.', $label, $maxLength));
        }

        return $trimmed;
    }

    private static function assertUsdNonNegative(Money $money, string $fieldLabel): void
    {
        if ($money->currency !== Currency::USD) {
            throw new InvalidValueException(sprintf('El %s base debe expresarse en USD.', $fieldLabel));
        }

        if ($money->isNegative()) {
            throw new InvalidValueException(sprintf('El %s no puede ser negativo.', $fieldLabel));
        }
    }

    private static function calculateMarginPercentage(Money $costUsd, Money $salePriceUsd): Percentage
    {
        if ($costUsd->isZero() || $salePriceUsd->isLessThan($costUsd)) {
            return Percentage::zero();
        }

        $profitCents = $salePriceUsd->amountCents - $costUsd->amountCents;
        $numerator = bcmul((string) $profitCents, '10000', 0);
        $twoNum = bcmul($numerator, '2', 0);
        $adjusted = bcadd($twoNum, (string) $costUsd->amountCents, 0);
        $twoDenom = bcmul((string) $costUsd->amountCents, '2', 0);
        $basisPoints = (int) bcdiv($adjusted, $twoDenom, 0);

        return Percentage::fromBasisPoints($basisPoints);
    }
}
