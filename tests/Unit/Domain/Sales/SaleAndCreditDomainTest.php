<?php

declare(strict_types=1);

namespace MultiPOS\Tests\Unit\Domain\Sales;

use DateTimeImmutable;
use MultiPOS\Domain\Receivables\Entity\CreditAccount;
use MultiPOS\Domain\Receivables\Entity\CreditPayment;
use MultiPOS\Domain\Receivables\ValueObject\CreditStatus;
use MultiPOS\Domain\Sales\Entity\Payment;
use MultiPOS\Domain\Sales\Entity\Sale;
use MultiPOS\Domain\Sales\Entity\SaleItem;
use MultiPOS\Domain\Sales\ValueObject\PaymentMethod;
use MultiPOS\Domain\Sales\ValueObject\SaleStatus;
use MultiPOS\Domain\Shared\Exception\DomainException;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\Sku;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use PHPUnit\Framework\TestCase;

final class SaleAndCreditDomainTest extends TestCase
{
    public function testMixedPaymentSaleCalculatesTotalsProfitAndAllowsVoidingOnce(): void
    {
        $now = new DateTimeImmutable('2026-06-10 14:00:00');
        $rate = ExchangeRate::fromDecimalString('60.0000');

        $item = new SaleItem(
            id: Uuid::fromString('11111111-1111-4111-8111-111111111111'),
            tenantProductId: Uuid::fromString('22222222-2222-4222-8222-222222222222'),
            skuSnapshot: Sku::fromString('VIV-PAN-001'),
            productNameSnapshot: 'Harina PAN 1Kg',
            quantity: 4,
            unitCostUsd: Money::usd(100),
            unitPriceUsd: Money::usd(150),
            unitPriceVes: $rate->convertUsdToVes(Money::usd(150)),
        );

        // Total = $6.00 (Bs. 360.00). Paga $2.00 efectivo USD + Bs. 240.00 Pago Movil ($4.00)
        $payments = [
            Payment::create(
                id: Uuid::fromString('33333333-3333-4333-8333-333333333333'),
                method: PaymentMethod::CASH_USD,
                amount: Money::usd(200),
                rate: $rate,
            ),
            Payment::create(
                id: Uuid::fromString('44444444-4444-4444-8444-444444444444'),
                method: PaymentMethod::PAGO_MOVIL,
                amount: Money::ves(24000),
                rate: $rate,
                reference: 'PM-987654',
            ),
        ];

        $sale = new Sale(
            id: Uuid::fromString('55555555-5555-4555-8555-555555555555'),
            tenantId: TenantId::fromString('66666666-6666-4666-8666-666666666666'),
            sellerUserId: Uuid::fromString('77777777-7777-4777-8777-777777777777'),
            customerId: null,
            invoiceNumber: 'FAC-000001',
            appliedRate: $rate,
            items: [$item],
            payments: $payments,
            status: SaleStatus::COMPLETED,
            createdAt: $now,
        );

        self::assertSame(600, $sale->totalUsd()->amountCents);
        self::assertSame(36000, $sale->totalVes()->amountCents);
        self::assertSame(400, $sale->totalCostUsd()->amountCents);
        self::assertSame(200, $sale->grossProfitUsd()->amountCents);
        self::assertSame(0, $sale->changeUsd()->amountCents);

        $sale->void(Uuid::fromString('77777777-7777-4777-8777-777777777777'), 'Error de cajero', $now);
        self::assertTrue($sale->isVoided());

        $this->expectException(DomainException::class);
        $sale->void(Uuid::fromString('77777777-7777-4777-8777-777777777777'), 'Segundo intento', $now);
    }

    public function testCreditSaleWithoutCustomerIsRejected(): void
    {
        $now = new DateTimeImmutable('2026-06-10 14:00:00');
        $rate = ExchangeRate::fromDecimalString('60.0000');

        $this->expectException(InvalidValueException::class);

        new Sale(
            id: Uuid::fromString('55555555-5555-4555-8555-555555555555'),
            tenantId: TenantId::fromString('66666666-6666-4666-8666-666666666666'),
            sellerUserId: Uuid::fromString('77777777-7777-4777-8777-777777777777'),
            customerId: null,
            invoiceNumber: 'FAC-000002',
            appliedRate: $rate,
            items: [
                new SaleItem(
                    id: Uuid::fromString('11111111-1111-4111-8111-111111111111'),
                    tenantProductId: Uuid::fromString('22222222-2222-4222-8222-222222222222'),
                    skuSnapshot: Sku::fromString('VIV-PAN-001'),
                    productNameSnapshot: 'Harina PAN 1Kg',
                    quantity: 1,
                    unitCostUsd: Money::usd(100),
                    unitPriceUsd: Money::usd(150),
                    unitPriceVes: Money::ves(9000),
                ),
            ],
            payments: [
                Payment::create(
                    id: Uuid::fromString('33333333-3333-4333-8333-333333333333'),
                    method: PaymentMethod::CREDIT,
                    amount: Money::usd(150),
                    rate: $rate,
                ),
            ],
            status: SaleStatus::COMPLETED,
            createdAt: $now,
        );
    }

    public function testCreditAccountProcessesPartialVesAndFinalUsdPayments(): void
    {
        $created = new DateTimeImmutable('2026-06-01 10:00:00');
        $due = new DateTimeImmutable('2026-06-15 23:59:59');

        $account = new CreditAccount(
            id: Uuid::fromString('99999999-9999-4999-8999-999999999999'),
            tenantId: TenantId::fromString('66666666-6666-4666-8666-666666666666'),
            saleId: Uuid::fromString('55555555-5555-4555-8555-555555555555'),
            customerId: Uuid::fromString('88888888-8888-4888-8888-888888888888'),
            originalAmountUsd: Money::usd(1000),
            balanceUsd: Money::usd(1000),
            dueDate: $due,
            status: CreditStatus::OPEN,
            payments: [],
            createdAt: $created,
        );

        // Abono parcial en Pago Movil Bs. 248.00 a tasa 62.0000 = $4.00
        $payment1 = CreditPayment::create(
            id: Uuid::fromString('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            method: PaymentMethod::PAGO_MOVIL,
            amountPaid: Money::ves(24800),
            rate: ExchangeRate::fromDecimalString('62.0000'),
            recordedByUserId: Uuid::fromString('77777777-7777-4777-8777-777777777777'),
            paidAt: new DateTimeImmutable('2026-06-05 11:00:00'),
            reference: 'PM-111222',
        );

        $account->registerPayment($payment1);
        self::assertSame(600, $account->balanceUsd()->amountCents);
        self::assertSame(CreditStatus::PARTIAL, $account->effectiveStatusAt(new DateTimeImmutable('2026-06-10 10:00:00')));
        self::assertSame(CreditStatus::OVERDUE, $account->effectiveStatusAt(new DateTimeImmutable('2026-06-20 10:00:00')));

        // Abono final en efectivo USD $6.00
        $payment2 = CreditPayment::create(
            id: Uuid::fromString('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'),
            method: PaymentMethod::CASH_USD,
            amountPaid: Money::usd(600),
            rate: ExchangeRate::fromDecimalString('63.0000'),
            recordedByUserId: Uuid::fromString('77777777-7777-4777-8777-777777777777'),
            paidAt: new DateTimeImmutable('2026-06-21 11:00:00'),
        );

        $account->registerPayment($payment2);
        self::assertSame(0, $account->balanceUsd()->amountCents);
        self::assertSame(CreditStatus::PAID, $account->effectiveStatusAt(new DateTimeImmutable('2026-06-21 12:00:00')));
    }
}
