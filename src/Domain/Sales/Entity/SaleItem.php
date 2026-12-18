<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Sales\Entity;

use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\Sku;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class SaleItem
{
    public string $productNameSnapshot;

    public function __construct(
        public Uuid $id,
        public Uuid $tenantProductId,
        public Sku $skuSnapshot,
        string $productNameSnapshot,
        public int $quantity,
        public Money $unitCostUsd,
        public Money $unitPriceUsd,
        public Money $unitPriceVes,
    ) {
        $trimmed = trim($productNameSnapshot);

        if ($trimmed === '') {
            throw new InvalidValueException('El nombre del producto en el detalle de venta no puede estar vacio.');
        }

        if ($this->quantity <= 0) {
            throw new InvalidValueException('La cantidad del item de venta debe ser mayor a cero.');
        }

        if ($this->unitCostUsd->currency !== Currency::USD || $this->unitCostUsd->isNegative()) {
            throw new InvalidValueException('El costo unitario debe estar en USD y no puede ser negativo.');
        }

        if ($this->unitPriceUsd->currency !== Currency::USD || $this->unitPriceUsd->isNegative()) {
            throw new InvalidValueException('El precio unitario USD no puede ser negativo.');
        }

        if ($this->unitPriceVes->currency !== Currency::VES || $this->unitPriceVes->isNegative()) {
            throw new InvalidValueException('El precio unitario VES no puede ser negativo.');
        }

        $this->productNameSnapshot = $trimmed;
    }

    public function lineTotalUsd(): Money
    {
        return $this->unitPriceUsd->multiplyByInt($this->quantity);
    }

    public function lineTotalVes(): Money
    {
        return $this->unitPriceVes->multiplyByInt($this->quantity);
    }

    public function lineCostUsd(): Money
    {
        return $this->unitCostUsd->multiplyByInt($this->quantity);
    }
}
