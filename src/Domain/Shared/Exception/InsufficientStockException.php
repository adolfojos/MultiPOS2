<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Shared\Exception;

final class InsufficientStockException extends DomainException
{
    public function __construct(string $sku, int $requested, int $available)
    {
        parent::__construct(
            sprintf('Stock insuficiente para SKU "%s": solicitado %d, disponible %d.', $sku, $requested, $available),
            'INSUFFICIENT_STOCK',
        );
    }
}
