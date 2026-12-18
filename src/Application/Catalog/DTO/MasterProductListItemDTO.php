<?php

declare(strict_types=1);

namespace MultiPOS\Application\Catalog\DTO;

use MultiPOS\Domain\Catalog\Entity\MasterProduct;

final readonly class MasterProductListItemDTO
{
    public function __construct(
        public MasterProduct $product,
        public ?string $proposedByTenantName,
    ) {}
}
