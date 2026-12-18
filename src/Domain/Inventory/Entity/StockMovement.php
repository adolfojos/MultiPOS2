<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Inventory\Entity;

use DateTimeImmutable;
use MultiPOS\Domain\Inventory\ValueObject\StockMovementType;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class StockMovement
{
    public function __construct(
        public Uuid $id,
        public TenantId $tenantId,
        public Uuid $tenantProductId,
        public StockMovementType $type,
        public int $quantityDelta,
        public int $resultingStock,
        public ?Uuid $referenceId,
        public Uuid $performedByUserId,
        public string $notes,
        public DateTimeImmutable $createdAt,
    ) {
        if ($this->quantityDelta === 0) {
            throw new InvalidValueException('El movimiento de stock debe tener un delta distinto de cero.');
        }

        if ($this->resultingStock < 0) {
            throw new InvalidValueException('El stock resultante del movimiento no puede ser negativo.');
        }
    }

    public function previousStock(): int
    {
        return $this->resultingStock - $this->quantityDelta;
    }
}
