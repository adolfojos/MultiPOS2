<?php

declare(strict_types=1);

namespace MultiPOS\Tests\Unit\Domain\Shared;

use DateTimeImmutable;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Barcode;
use MultiPOS\Domain\Shared\ValueObject\BimonetaryAmount;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\DateRange;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\Percentage;
use MultiPOS\Domain\Shared\ValueObject\PhoneNumber;
use MultiPOS\Domain\Shared\ValueObject\Rif;
use MultiPOS\Domain\Shared\ValueObject\Sku;
use PHPUnit\Framework\TestCase;

final class BimonetaryMathTest extends TestCase
{
    public function testExchangeRateConvertsUsdAndVesWithExactHalfUpRounding(): void
    {
        $rate = ExchangeRate::fromDecimalString('52.3450');
        $usd = Money::fromDecimalString('1.00', Currency::USD);

        $ves = $rate->convertUsdToVes($usd);

        self::assertSame(5235, $ves->amountCents);
        self::assertSame('52.35', $ves->toDecimalString());
        self::assertSame('Bs. 52.35', $ves->formatWithSymbol());

        $rateDown = ExchangeRate::fromDecimalString('52.3449');
        self::assertSame(5234, $rateDown->convertUsdToVes($usd)->amountCents);

        $roundTripUsd = $rate->convertVesToUsd(Money::ves(523450));
        self::assertSame(10000, $roundTripUsd->amountCents);
        self::assertSame('100.00', $roundTripUsd->toDecimalString());
    }

    public function testMoneyAppliesProfitMarginWithoutFloatDrift(): void
    {
        $cost = Money::fromDecimalString('10.00', Currency::USD);
        $margin = Percentage::fromDecimalString('35.50');

        $salePrice = $cost->applyMargin($margin);

        self::assertSame(1355, $salePrice->amountCents);
        self::assertSame('13.55', $salePrice->toDecimalString());
    }

    public function testBimonetaryAmountKeepsConsistentUsdAndVes(): void
    {
        $rate = ExchangeRate::fromDecimalString('60.2500');
        $amount = BimonetaryAmount::fromUsd(Money::usd(250), $rate);

        self::assertSame('2.50', $amount->usd->toDecimalString());
        self::assertSame('150.63', $amount->ves->toDecimalString());
    }

    public function testCannotAddDifferentCurrencies(): void
    {
        $this->expectException(InvalidValueException::class);

        Money::usd(100)->add(Money::ves(100));
    }

    public function testVenezuelanValueObjectsNormalizeAndValidate(): void
    {
        $rif = Rif::fromString('j 12345678 9');
        self::assertSame('J-12345678-9', $rif->value);

        $phone = PhoneNumber::fromString('0414-123 45 67');
        self::assertSame('+584141234567', $phone->e164);
        self::assertSame('584141234567', $phone->toWhatsAppDigits());

        $barcode = Barcode::fromString('7591016001011');
        self::assertSame('7591016001011', $barcode->value);

        $sku = Sku::fromString(' har-pan-1kg ');
        self::assertSame('HAR-PAN-1KG', $sku->value);

        $range = new DateRange(
            new DateTimeImmutable('2026-01-01 00:00:00'),
            new DateTimeImmutable('2026-01-31 23:59:59'),
        );
        self::assertTrue($range->contains(new DateTimeImmutable('2026-01-15 12:00:00')));
    }

    public function testInvalidBarcodeChecksumThrowsException(): void
    {
        $this->expectException(InvalidValueException::class);

        Barcode::fromString('7591016001010');
    }
}
