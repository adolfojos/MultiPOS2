<?php

declare(strict_types=1);

namespace MultiPOS\Domain\ExchangeRate\ValueObject;

enum RateSource: string
{
    case BCV_AUTO = 'BCV_AUTO';
    case MANUAL_OVERRIDE = 'MANUAL_OVERRIDE';
}
