<?php

declare(strict_types=1);

namespace MultiPOS\Domain\ExchangeRate\Entity;

use DateTimeImmutable;
use MultiPOS\Domain\ExchangeRate\ValueObject\RateSource;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class ExchangeRateRecord
{
    public function __construct(
        public Uuid $id,
        public ?TenantId $tenantId,
        public ExchangeRate $rate,
        public RateSource $source,
        public DateTimeImmutable $effectiveAt,
        public ?Uuid $createdByUserId = null,
        public ?string $notes = null,
    ) {
        if ($this->source === RateSource::BCV_AUTO && $this->tenantId !== null) {
            throw new InvalidValueException('Una tasa oficial BCV_AUTO es global y no debe asignarse a un tenant.');
        }

        if ($this->source === RateSource::MANUAL_OVERRIDE && $this->tenantId === null) {
            throw new InvalidValueException('Un ajuste manual de tasa requiere un TenantId.');
        }
    }
}
