<?php

declare(strict_types=1);

namespace MultiPOS\Application\Sales\DTO;

use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class SaleItemInput
{
    public function __construct(
        public Uuid $tenantProductId,
        public int $quantity,
    ) {}
}
