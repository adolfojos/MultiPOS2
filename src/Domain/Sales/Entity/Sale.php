<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Sales\Entity;

use DateTimeImmutable;
use MultiPOS\Domain\Sales\ValueObject\SaleStatus;
use MultiPOS\Domain\Shared\Exception\DomainException;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final class Sale
{
    private readonly Money $totalUsd;

    private readonly Money $totalVes;

    private readonly Money $totalCostUsd;

    private readonly Money $paidUsd;

    private readonly Money $creditUsd;

    private readonly Money $changeUsd;

    /**
     * @param non-empty-list<SaleItem> $items
     * @param non-empty-list<Payment> $payments
     */
    public function __construct(
        private readonly Uuid $id,
        private readonly TenantId $tenantId,
        private readonly Uuid $sellerUserId,
        private readonly ?Uuid $customerId,
        private readonly string $invoiceNumber,
        private readonly ExchangeRate $appliedRate,
        private readonly array $items,
        private readonly array $payments,
        private SaleStatus $status,
        private readonly DateTimeImmutable $createdAt,
        private ?DateTimeImmutable $voidedAt = null,
        private ?Uuid $voidedByUserId = null,
        private ?string $voidReason = null,
    ) {
        if (trim($this->invoiceNumber) === '') {
            throw new InvalidValueException('El numero de comprobante/factura no puede estar vacio.');
        }

        $totalUsd = Money::zero(Currency::USD);
        $totalVes = Money::zero(Currency::VES);
        $totalCostUsd = Money::zero(Currency::USD);

        foreach ($this->items as $item) {
            $totalUsd = $totalUsd->add($item->lineTotalUsd());
            $totalVes = $totalVes->add($item->lineTotalVes());
            $totalCostUsd = $totalCostUsd->add($item->lineCostUsd());
        }

        $paidUsd = Money::zero(Currency::USD);
        $creditUsd = Money::zero(Currency::USD);

        foreach ($this->payments as $payment) {
            $paidUsd = $paidUsd->add($payment->equivalentUsd);

            if ($payment->method->isCredit()) {
                $creditUsd = $creditUsd->add($payment->equivalentUsd);
            }
        }

        if ($creditUsd->isPositive() && $this->customerId === null) {
            throw new InvalidValueException('Toda venta que incluya pago a credito requiere un cliente asociado.');
        }

        if ($paidUsd->isLessThan($totalUsd)) {
            throw new InvalidValueException(
                sprintf(
                    'El total pagado (%s) es menor al total de la venta (%s).',
                    $paidUsd->formatWithSymbol(),
                    $totalUsd->formatWithSymbol(),
                ),
            );
        }

        $changeUsd = $paidUsd->subtract($totalUsd);

        if ($creditUsd->isPositive() && $changeUsd->isPositive()) {
            throw new InvalidValueException('Una venta con monto a credito no puede generar vuelto.');
        }

        $this->totalUsd = $totalUsd;
        $this->totalVes = $totalVes;
        $this->totalCostUsd = $totalCostUsd;
        $this->paidUsd = $paidUsd;
        $this->creditUsd = $creditUsd;
        $this->changeUsd = $changeUsd;
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function tenantId(): TenantId
    {
        return $this->tenantId;
    }

    public function sellerUserId(): Uuid
    {
        return $this->sellerUserId;
    }

    public function customerId(): ?Uuid
    {
        return $this->customerId;
    }

    public function invoiceNumber(): string
    {
        return $this->invoiceNumber;
    }

    public function appliedRate(): ExchangeRate
    {
        return $this->appliedRate;
    }

    /**
     * @return non-empty-list<SaleItem>
     */
    public function items(): array
    {
        return $this->items;
    }

    /**
     * @return non-empty-list<Payment>
     */
    public function payments(): array
    {
        return $this->payments;
    }

    public function status(): SaleStatus
    {
        return $this->status;
    }

    public function isVoided(): bool
    {
        return $this->status === SaleStatus::VOIDED;
    }

    public function totalUsd(): Money
    {
        return $this->totalUsd;
    }

    public function totalVes(): Money
    {
        return $this->totalVes;
    }

    public function totalCostUsd(): Money
    {
        return $this->totalCostUsd;
    }

    public function grossProfitUsd(): Money
    {
        return $this->totalUsd->subtract($this->totalCostUsd);
    }

    public function paidUsd(): Money
    {
        return $this->paidUsd;
    }

    public function creditUsd(): Money
    {
        return $this->creditUsd;
    }

    public function changeUsd(): Money
    {
        return $this->changeUsd;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function voidedAt(): ?DateTimeImmutable
    {
        return $this->voidedAt;
    }

    public function voidedByUserId(): ?Uuid
    {
        return $this->voidedByUserId;
    }

    public function voidReason(): ?string
    {
        return $this->voidReason;
    }

    public function void(Uuid $actorUserId, string $reason, DateTimeImmutable $at): void
    {
        if ($this->status === SaleStatus::VOIDED) {
            throw new DomainException('La venta ya se encuentra anulada.', 'SALE_ALREADY_VOIDED');
        }

        $trimmedReason = trim($reason);

        if ($trimmedReason === '') {
            throw new InvalidValueException('Debe indicar un motivo para anular la venta.');
        }

        $this->status = SaleStatus::VOIDED;
        $this->voidedByUserId = $actorUserId;
        $this->voidReason = $trimmedReason;
        $this->voidedAt = $at;
    }
}
