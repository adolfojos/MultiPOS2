<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Tenancy\ValueObject;

use MultiPOS\Domain\Shared\Exception\InvalidValueException;

final readonly class BankAccountInfo
{
    public string $bankName;

    public string $channel;

    public string $holderName;

    public string $holderDocument;

    public string $accountOrPhone;

    public function __construct(
        string $bankName,
        string $channel,
        string $holderName,
        string $holderDocument,
        string $accountOrPhone,
    ) {
        $this->bankName = trim($bankName);
        $this->channel = trim($channel);
        $this->holderName = trim($holderName);
        $this->holderDocument = trim($holderDocument);
        $this->accountOrPhone = trim($accountOrPhone);

        if ($this->bankName === '' || $this->channel === '' || $this->accountOrPhone === '') {
            throw new InvalidValueException('Los datos bancarios del comercio requieren banco, canal y cuenta/telefono.');
        }
    }
}
