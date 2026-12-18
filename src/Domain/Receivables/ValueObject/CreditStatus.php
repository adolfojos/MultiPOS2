<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Receivables\ValueObject;

enum CreditStatus: string
{
    case OPEN = 'OPEN';
    case PARTIAL = 'PARTIAL';
    case PAID = 'PAID';
    case OVERDUE = 'OVERDUE';
}
