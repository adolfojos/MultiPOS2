<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Shared\ValueObject;

use MultiPOS\Domain\Shared\Exception\InvalidValueException;

final readonly class BimonetaryAmount
{
    public function __construct(
        public Money $usd,
        public Money $ves,
        public ExchangeRate $rate,
    ) {
        if ($this->usd->currency !== Currency::USD) {
            throw new InvalidValueException('El componente USD debe tener moneda USD.');
        }

        if ($this->ves->currency !== Currency::VES) {
            throw new InvalidValueException('El componente VES debe tener moneda VES.');
        }
    }

    public static function fromUsd(Money $usd, ExchangeRate $rate): self
    {
        return new self($usd, $rate->convertUsdToVes($usd), $rate);
    }

    public static function fromVes(Money $ves, ExchangeRate $rate): self
    {
        return new self($rate->convertVesToUsd($ves), $ves, $rate);
    }
}
