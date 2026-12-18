<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Tenancy\ValueObject;

enum LicenseStatus: string
{
    case ACTIVE = 'ACTIVE';
    case GRACE_PERIOD = 'GRACE_PERIOD';
    case EXPIRED = 'EXPIRED';
    case REVOKED = 'REVOKED';

    public function allowsOperation(): bool
    {
        return match ($this) {
            self::ACTIVE, self::GRACE_PERIOD => true,
            self::EXPIRED, self::REVOKED => false,
        };
    }
}
