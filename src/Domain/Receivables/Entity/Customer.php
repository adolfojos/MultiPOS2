<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Receivables\Entity;

use DateTimeImmutable;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\DocumentId;
use MultiPOS\Domain\Shared\ValueObject\Email;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\PhoneNumber;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final class Customer
{
    private string $fullName;

    private DocumentId $documentId;

    private ?Money $creditLimitUsd;

    public function __construct(
        private readonly Uuid $id,
        private readonly TenantId $tenantId,
        string $fullName,
        string|DocumentId $documentId,
        private ?PhoneNumber $whatsappPhone,
        private ?Email $email,
        private readonly DateTimeImmutable $createdAt,
        ?Money $creditLimitUsd = null,
        private bool $active = true,
    ) {
        $trimmedName = trim($fullName);

        if ($trimmedName === '') {
            throw new InvalidValueException('El nombre completo del cliente no puede estar vacio.');
        }

        self::assertValidCreditLimit($creditLimitUsd);

        $this->fullName = $trimmedName;
        $this->documentId = $documentId instanceof DocumentId ? $documentId : DocumentId::fromString($documentId);
        $this->creditLimitUsd = $creditLimitUsd;
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function tenantId(): TenantId
    {
        return $this->tenantId;
    }

    public function fullName(): string
    {
        return $this->fullName;
    }

    public function documentId(): string
    {
        return $this->documentId->value;
    }

    public function documentIdObject(): DocumentId
    {
        return $this->documentId;
    }

    public function whatsappPhone(): ?PhoneNumber
    {
        return $this->whatsappPhone;
    }

    public function hasWhatsApp(): bool
    {
        return $this->whatsappPhone !== null;
    }

    public function email(): ?Email
    {
        return $this->email;
    }

    public function creditLimitUsd(): ?Money
    {
        return $this->creditLimitUsd;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updateProfile(
        string $fullName,
        string|DocumentId $documentId,
        ?PhoneNumber $whatsappPhone,
        ?Email $email,
        ?Money $creditLimitUsd = null,
    ): void {
        $trimmedName = trim($fullName);

        if ($trimmedName === '') {
            throw new InvalidValueException('El nombre completo del cliente es obligatorio.');
        }

        self::assertValidCreditLimit($creditLimitUsd);

        $this->fullName = $trimmedName;
        $this->documentId = $documentId instanceof DocumentId ? $documentId : DocumentId::fromString($documentId);
        $this->whatsappPhone = $whatsappPhone;
        $this->email = $email;
        $this->creditLimitUsd = $creditLimitUsd;
    }

    public function deactivate(): void
    {
        $this->active = false;
    }

    public function activate(): void
    {
        $this->active = true;
    }

    private static function assertValidCreditLimit(?Money $creditLimitUsd): void
    {
        if ($creditLimitUsd === null) {
            return;
        }

        if ($creditLimitUsd->currency !== Currency::USD) {
            throw new InvalidValueException('El limite de credito del cliente debe expresarse en USD.');
        }

        if ($creditLimitUsd->isNegative()) {
            throw new InvalidValueException('El limite de credito no puede ser negativo.');
        }
    }
}
