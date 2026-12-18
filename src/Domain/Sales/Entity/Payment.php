<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Sales\Entity;

use MultiPOS\Domain\Sales\ValueObject\PaymentMethod;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class Payment
{
    public ?string $reference;

    public function __construct(
        public Uuid $id,
        public PaymentMethod $method,
        public Money $amount,
        public Money $equivalentUsd,
        ?string $reference = null,
    ) {
        if (!$this->amount->isPositive()) {
            throw new InvalidValueException('El monto de un pago debe ser estrictamente positivo.');
        }

        if ($this->equivalentUsd->currency !== Currency::USD || !$this->equivalentUsd->isPositive()) {
            throw new InvalidValueException('El equivalente en USD del pago debe ser positivo y estar en moneda USD.');
        }

        if ($this->method === PaymentMethod::CREDIT && $this->amount->currency !== Currency::USD) {
            throw new InvalidValueException('Los montos registrados a credito deben expresarse en USD.');
        }

        $this->reference = $reference !== null && trim($reference) !== '' ? trim($reference) : null;
    }

    public static function create(
        Uuid $id,
        PaymentMethod $method,
        Money $amount,
        ExchangeRate $rate,
        ?string $reference = null,
    ): self {
        $equivalentUsd = $amount->currency === Currency::USD
            ? $amount
            : $rate->convertVesToUsd($amount);

        return new self($id, $method, $amount, $equivalentUsd, $reference);
    }
}
