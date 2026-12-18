<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Tenancy\ValueObject;

enum TenantStatus: string
{
    case ACTIVE = 'ACTIVE';
    case TRIAL = 'TRIAL';
    case SUSPENDED = 'SUSPENDED';

    public function allowsOperation(): bool
    {
        return match ($this) {
            self::ACTIVE, self::TRIAL => true,
            self::SUSPENDED => false,
        };
    }
}
