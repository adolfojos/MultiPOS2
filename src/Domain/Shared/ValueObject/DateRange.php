<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Shared\ValueObject;

use DateTimeImmutable;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;

final readonly class DateRange
{
    public function __construct(
        public DateTimeImmutable $from,
        public DateTimeImmutable $to,
    ) {
        if ($this->from > $this->to) {
            throw new InvalidValueException('La fecha inicial del rango no puede ser posterior a la fecha final.');
        }
    }

    public function contains(DateTimeImmutable $instant): bool
    {
        return $instant >= $this->from && $instant <= $this->to;
    }
}
