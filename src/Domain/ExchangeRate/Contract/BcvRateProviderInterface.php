<?php

declare(strict_types=1);

namespace MultiPOS\Domain\ExchangeRate\Contract;

use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;

interface BcvRateProviderInterface
{
    public function fetchOfficialUsdRate(): ExchangeRate;
}
