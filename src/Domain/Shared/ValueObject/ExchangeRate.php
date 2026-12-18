<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Shared\ValueObject;

use MultiPOS\Domain\Shared\Exception\InvalidValueException;

final readonly class ExchangeRate
{
    public const int SCALE = 10000;

    private const string DECIMAL_PATTERN = '/^(\d+)(?:\.(\d{1,4}))?$/';

    public function __construct(
        public int $rateScaled,
    ) {
        if ($this->rateScaled <= 0) {
            throw new InvalidValueException('La tasa de cambio debe ser estrictamente mayor a cero.');
        }
    }

    public static function fromDecimalString(string $rate): self
    {
        $trimmed = str_replace(',', '.', trim($rate));

        if (preg_match(self::DECIMAL_PATTERN, $trimmed, $matches) !== 1) {
            throw new InvalidValueException(sprintf('Formato de tasa de cambio invalido: "%s".', $rate));
        }

        $wholePart = (int) $matches[1];
        $fractionPart = isset($matches[2]) ? (int) str_pad($matches[2], 4, '0', STR_PAD_RIGHT) : 0;

        return new self(($wholePart * self::SCALE) + $fractionPart);
    }

    public function convertUsdToVes(Money $usd): Money
    {
        if ($usd->currency !== Currency::USD) {
            throw new InvalidValueException('Se esperaba un monto en USD para convertir a VES.');
        }

        $vesCents = self::scaleAndRoundHalfUp($usd->amountCents, $this->rateScaled, self::SCALE);

        return Money::ves($vesCents);
    }

    public function convertVesToUsd(Money $ves): Money
    {
        if ($ves->currency !== Currency::VES) {
            throw new InvalidValueException('Se esperaba un monto en VES para convertir a USD.');
        }

        $usdCents = self::scaleAndRoundHalfUp($ves->amountCents, self::SCALE, $this->rateScaled);

        return Money::usd($usdCents);
    }

    public function toDecimalString(): string
    {
        $whole = intdiv($this->rateScaled, self::SCALE);
        $fraction = $this->rateScaled % self::SCALE;

        return sprintf('%d.%04d', $whole, $fraction);
    }

    public function equals(self $other): bool
    {
        return $this->rateScaled === $other->rateScaled;
    }

    private static function scaleAndRoundHalfUp(int $amountCents, int $multiplier, int $denominator): int
    {
        if ($amountCents === 0) {
            return 0;
        }

        $sign = $amountCents < 0 ? -1 : 1;
        $numerator = bcmul((string) abs($amountCents), (string) $multiplier, 0);
        $twoNum = bcmul($numerator, '2', 0);
        $adjusted = bcadd($twoNum, (string) $denominator, 0);
        $twoDenom = bcmul((string) $denominator, '2', 0);
        $quotient = bcdiv($adjusted, $twoDenom, 0);

        return $sign * (int) $quotient;
    }
}
