<?php

declare(strict_types=1);

namespace MultiPOS\Application\ExchangeRate\DTO;

use DateTimeImmutable;
use MultiPOS\Domain\ExchangeRate\ValueObject\RateSource;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;

final readonly class EffectiveRateDTO
{
    public function __construct(
        public ExchangeRate $rate,
        public RateSource $source,
        public DateTimeImmutable $effectiveAt,
        public bool $isTenantManualOverride,
    ) {}
}
