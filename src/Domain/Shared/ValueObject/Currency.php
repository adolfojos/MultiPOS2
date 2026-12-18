<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Shared\ValueObject;

enum Currency: string
{
    case USD = 'USD';
    case VES = 'VES';

    public function symbol(): string
    {
        return match ($this) {
            self::USD => 'USD',
            self::VES => 'Bs.',
        };
    }
}
