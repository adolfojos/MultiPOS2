<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Receivables\Entity;

use DateTimeImmutable;
use MultiPOS\Domain\Receivables\ValueObject\CreditStatus;
use MultiPOS\Domain\Shared\Exception\DomainException;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\BimonetaryAmount;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final class CreditAccount
{
    /**
     * @param list<CreditPayment> $payments
     */
    public function __construct(
        private readonly Uuid $id,
        private readonly TenantId $tenantId,
        private readonly Uuid $saleId,
        private readonly Uuid $customerId,
        private readonly Money $originalAmountUsd,
        private Money $balanceUsd,
        private readonly DateTimeImmutable $dueDate,
        private CreditStatus $status,
        private array $payments,
        private readonly DateTimeImmutable $createdAt,
    ) {
        if ($this->originalAmountUsd->currency !== Currency::USD || !$this->originalAmountUsd->isPositive()) {
            throw new InvalidValueException('El monto original del credito debe ser positivo y estar en USD.');
        }

        if ($this->balanceUsd->currency !== Currency::USD || $this->balanceUsd->isNegative()) {
            throw new InvalidValueException('El saldo pendiente del credito debe estar en USD y no puede ser negativo.');
        }

        if ($this->balanceUsd->isGreaterThan($this->originalAmountUsd)) {
            throw new InvalidValueException('El saldo pendiente no puede superar el monto original del credito.');
        }
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function tenantId(): TenantId
    {
        return $this->tenantId;
    }

    public function saleId(): Uuid
    {
        return $this->saleId;
    }

    public function customerId(): Uuid
    {
        return $this->customerId;
    }

    public function originalAmountUsd(): Money
    {
        return $this->originalAmountUsd;
    }

    public function balanceUsd(): Money
    {
        return $this->balanceUsd;
    }

    public function dueDate(): DateTimeImmutable
    {
        return $this->dueDate;
    }

    public function storedStatus(): CreditStatus
    {
        return $this->status;
    }

    public function effectiveStatusAt(DateTimeImmutable $now): CreditStatus
    {
        if ($this->balanceUsd->isZero()) {
            return CreditStatus::PAID;
        }

        if ($now > $this->dueDate) {
            return CreditStatus::OVERDUE;
        }

        if ($this->balanceUsd->isLessThan($this->originalAmountUsd)) {
            return CreditStatus::PARTIAL;
        }

        return CreditStatus::OPEN;
    }

    /**
     * @return list<CreditPayment>
     */
    public function payments(): array
    {
        return $this->payments;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function balanceAtRate(ExchangeRate $currentRate): BimonetaryAmount
    {
        return BimonetaryAmount::fromUsd($this->balanceUsd, $currentRate);
    }

    public function registerPayment(CreditPayment $payment): void
    {
        if ($this->balanceUsd->isZero()) {
            throw new DomainException('La cuenta por cobrar ya se encuentra pagada en su totalidad.', 'CREDIT_ALREADY_PAID');
        }

        if ($payment->appliedUsd->isGreaterThan($this->balanceUsd)) {
            throw new InvalidValueException(
                sprintf(
                    'El abono (%s) excede el saldo pendiente (%s).',
                    $payment->appliedUsd->formatWithSymbol(),
                    $this->balanceUsd->formatWithSymbol(),
                ),
            );
        }

        $this->payments[] = $payment;
        $this->balanceUsd = $this->balanceUsd->subtract($payment->appliedUsd);
        $this->status = $this->balanceUsd->isZero() ? CreditStatus::PAID : CreditStatus::PARTIAL;
    }
}
