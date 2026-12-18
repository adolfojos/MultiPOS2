<?php

declare(strict_types=1);

namespace MultiPOS\Application\Inventory\DTO;

use MultiPOS\Domain\Inventory\Entity\StockMovement;

final readonly class StockMovementDetailDTO
{
    public function __construct(
        public StockMovement $movement,
        public ?string $performedByName,
        public ?string $invoiceNumber,
    ) {}
}
