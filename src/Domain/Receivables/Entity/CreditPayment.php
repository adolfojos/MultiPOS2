<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Receivables\Entity;

use DateTimeImmutable;
use MultiPOS\Domain\Sales\ValueObject\PaymentMethod;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class CreditPayment
{
    public ?string $reference;

    public function __construct(
        public Uuid $id,
        public PaymentMethod $method,
        public Money $amountPaid,
        public ExchangeRate $appliedRate,
        public Money $appliedUsd,
        public Uuid $recordedByUserId,
        public DateTimeImmutable $paidAt,
        ?string $reference = null,
    ) {
        if ($this->method->isCredit()) {
            throw new InvalidValueException('No se puede abonar una cuenta por cobrar con metodo CREDIT.');
        }

        if (!$this->amountPaid->isPositive()) {
            throw new InvalidValueException('El monto del abono debe ser positivo.');
        }

        if ($this->appliedUsd->currency !== Currency::USD || !$this->appliedUsd->isPositive()) {
            throw new InvalidValueException('El monto aplicado en USD del abono debe ser positivo.');
        }

        $this->reference = $reference !== null && trim($reference) !== '' ? trim($reference) : null;
    }

    public static function create(
        Uuid $id,
        PaymentMethod $method,
        Money $amountPaid,
        ExchangeRate $rate,
        Uuid $recordedByUserId,
        DateTimeImmutable $paidAt,
        ?string $reference = null,
    ): self {
        $appliedUsd = $amountPaid->currency === Currency::USD
            ? $amountPaid
            : $rate->convertVesToUsd($amountPaid);

        return new self(
            id: $id,
            method: $method,
            amountPaid: $amountPaid,
            appliedRate: $rate,
            appliedUsd: $appliedUsd,
            recordedByUserId: $recordedByUserId,
            paidAt: $paidAt,
            reference: $reference,
        );
    }
}
