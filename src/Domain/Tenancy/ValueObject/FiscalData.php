<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Tenancy\ValueObject;

use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\PhoneNumber;
use MultiPOS\Domain\Shared\ValueObject\Rif;

final readonly class FiscalData
{
    public string $legalName;

    public string $fiscalAddress;

    public function __construct(
        string $legalName,
        public Rif $rif,
        string $fiscalAddress,
        public PhoneNumber $phone,
    ) {
        $trimmedName = trim($legalName);
        $trimmedAddress = trim($fiscalAddress);

        if ($trimmedName === '') {
            throw new InvalidValueException('La razon social fiscal no puede estar vacia.');
        }

        if ($trimmedAddress === '') {
            throw new InvalidValueException('La direccion fiscal no puede estar vacia.');
        }

        $this->legalName = $trimmedName;
        $this->fiscalAddress = $trimmedAddress;
    }
}
