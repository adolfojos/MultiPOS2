<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Catalog\Contract;

use MultiPOS\Domain\Catalog\Entity\MasterProduct;
use MultiPOS\Domain\Catalog\ValueObject\VerificationStatus;
use MultiPOS\Domain\Shared\ValueObject\Barcode;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

interface MasterProductRepositoryInterface
{
    public function findById(Uuid $id): ?MasterProduct;

    public function findByBarcode(Barcode $barcode): ?MasterProduct;

    /**
     * @return list<MasterProduct>
     */
    public function search(?string $query = null, ?VerificationStatus $status = null, int $limit = 50, int $offset = 0): array;

    public function countByFilters(?string $query = null, ?VerificationStatus $status = null): int;

    /**
     * @return array{all: int, verified: int, pending: int, rejected: int}
     */
    public function countGroupedByStatus(?string $query = null): array;

    public function save(MasterProduct $product): void;
}
