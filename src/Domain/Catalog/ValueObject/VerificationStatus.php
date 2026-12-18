<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Catalog\ValueObject;

enum VerificationStatus: string
{
    case PENDING = 'PENDING';
    case VERIFIED = 'VERIFIED';
    case REJECTED = 'REJECTED';
}
