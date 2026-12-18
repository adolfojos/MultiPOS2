<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Tenancy\ValueObject;

use MultiPOS\Domain\Shared\Exception\InvalidValueException;

final readonly class TicketConfig
{
    public function __construct(
        public string $headerText = '',
        public string $footerText = 'Gracias por su compra',
        public bool $showRif = true,
        public bool $showExchangeRate = true,
        public int $paperWidthMm = 80,
    ) {
        if (!in_array($this->paperWidthMm, [58, 80], true)) {
            throw new InvalidValueException('El ancho de papel termico debe ser 58mm u 80mm.');
        }
    }
}
