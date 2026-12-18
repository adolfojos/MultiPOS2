<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Shared\ValueObject;

use MultiPOS\Domain\Shared\Exception\InvalidValueException;

final readonly class Money
{
    private const string DECIMAL_PATTERN = '/^(-)?(\d+)(?:\.(\d{1,2}))?$/';

    public function __construct(
        public int $amountCents,
        public Currency $currency,
    ) {}

    public static function usd(int $amountCents): self
    {
        return new self($amountCents, Currency::USD);
    }

    public static function ves(int $amountCents): self
    {
        return new self($amountCents, Currency::VES);
    }

    public static function zero(Currency $currency): self
    {
        return new self(0, $currency);
    }

    public static function fromDecimalString(string $amount, Currency $currency): self
    {
        $trimmed = trim($amount);

        if (preg_match(self::DECIMAL_PATTERN, $trimmed, $matches) !== 1) {
            throw new InvalidValueException(sprintf('Monto decimal invalido: "%s".', $amount));
        }

        $isNegative = $matches[1] === '-';
        $wholePart = (int) $matches[2];
        $fractionPart = isset($matches[3]) ? (int) str_pad($matches[3], 2, '0', STR_PAD_RIGHT) : 0;

        $cents = ($wholePart * 100) + $fractionPart;

        return new self($isNegative ? -$cents : $cents, $currency);
    }

    public function add(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->amountCents + $other->amountCents, $this->currency);
    }

    public function subtract(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->amountCents - $other->amountCents, $this->currency);
    }

    public function multiplyByInt(int $factor): self
    {
        return new self($this->amountCents * $factor, $this->currency);
    }

    public function applyMargin(Percentage $margin): self
    {
        $multiplier = 10000 + $margin->basisPoints;
        $absCents = abs($this->amountCents);
        $sign = $this->amountCents < 0 ? -1 : 1;

        $numerator = bcmul((string) $absCents, (string) $multiplier, 0);
        $twoNum = bcmul($numerator, '2', 0);
        $adjusted = bcadd($twoNum, '10000', 0);
        $quotient = bcdiv($adjusted, '20000', 0);

        return new self($sign * (int) $quotient, $this->currency);
    }

    public function isZero(): bool
    {
        return $this->amountCents === 0;
    }

    public function isPositive(): bool
    {
        return $this->amountCents > 0;
    }

    public function isNegative(): bool
    {
        return $this->amountCents < 0;
    }

    public function isGreaterThan(self $other): bool
    {
        $this->assertSameCurrency($other);

        return $this->amountCents > $other->amountCents;
    }

    public function isGreaterThanOrEqual(self $other): bool
    {
        $this->assertSameCurrency($other);

        return $this->amountCents >= $other->amountCents;
    }

    public function isLessThan(self $other): bool
    {
        $this->assertSameCurrency($other);

        return $this->amountCents < $other->amountCents;
    }

    public function equals(self $other): bool
    {
        return $this->currency === $other->currency && $this->amountCents === $other->amountCents;
    }

    public function toDecimalString(): string
    {
        $sign = $this->amountCents < 0 ? '-' : '';
        $abs = abs($this->amountCents);
        $major = intdiv($abs, 100);
        $minor = $abs % 100;

        return sprintf('%s%d.%02d', $sign, $major, $minor);
    }

    public function formatWithSymbol(): string
    {
        return sprintf('%s %s', $this->currency->symbol(), $this->toDecimalString());
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidValueException(
                sprintf(
                    'No se pueden operar monedas distintas: %s y %s.',
                    $this->currency->value,
                    $other->currency->value,
                ),
            );
        }
    }
}
