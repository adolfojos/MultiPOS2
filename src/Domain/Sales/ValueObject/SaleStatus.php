<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Sales\ValueObject;

enum SaleStatus: string
{
    case COMPLETED = 'COMPLETED';
    case VOIDED = 'VOIDED';
}
