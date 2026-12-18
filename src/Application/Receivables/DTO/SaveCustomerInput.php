<?php

declare(strict_types=1);

namespace MultiPOS\Application\Receivables\DTO;

use MultiPOS\Domain\Shared\ValueObject\DocumentId;
use MultiPOS\Domain\Shared\ValueObject\Email;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\PhoneNumber;

final readonly class SaveCustomerInput
{
    public function __construct(
        public string $fullName,
        public DocumentId $documentId,
        public ?PhoneNumber $whatsappPhone = null,
        public ?Email $email = null,
        public ?Money $creditLimitUsd = null,
    ) {}
}
