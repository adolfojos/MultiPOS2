<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Catalog\Entity;

use DateTimeImmutable;
use MultiPOS\Domain\Catalog\ValueObject\UnitOfMeasure;
use MultiPOS\Domain\Catalog\ValueObject\VerificationStatus;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Barcode;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final class MasterProduct
{
    private string $name;

    private string $brand;

    private string $baseCategory;

    private ?string $imageUrl;

    private ?string $shortDescription;

    private ?string $rejectionReason;

    public function __construct(
        private readonly Uuid $id,
        private Barcode $barcode,
        string $name,
        string $brand,
        private UnitOfMeasure $unitOfMeasure,
        string $baseCategory,
        ?string $imageUrl,
        private VerificationStatus $verificationStatus,
        private readonly DateTimeImmutable $createdAt,
        private DateTimeImmutable $updatedAt,
        ?string $shortDescription = null,
        private readonly ?TenantId $proposedByTenantId = null,
        ?string $rejectionReason = null,
    ) {
        $this->name = self::requireNonEmpty($name, 'El nombre del producto maestro no puede estar vacio.');
        $this->brand = self::requireNonEmpty($brand, 'La marca del producto maestro no puede estar vacia.');
        $this->baseCategory = self::requireNonEmpty($baseCategory, 'La categoria base del producto maestro no puede estar vacia.');
        $this->imageUrl = self::normalizeOptionalUrl($imageUrl);
        $this->shortDescription = self::normalizeOptionalText($shortDescription, 180, 'La descripcion corta');
        $this->rejectionReason = self::normalizeOptionalText($rejectionReason, 255, 'El motivo de rechazo');
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function barcode(): Barcode
    {
        return $this->barcode;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function brand(): string
    {
        return $this->brand;
    }

    public function unitOfMeasure(): UnitOfMeasure
    {
        return $this->unitOfMeasure;
    }

    public function baseCategory(): string
    {
        return $this->baseCategory;
    }

    public function imageUrl(): ?string
    {
        return $this->imageUrl;
    }

    public function shortDescription(): ?string
    {
        return $this->shortDescription;
    }

    public function verificationStatus(): VerificationStatus
    {
        return $this->verificationStatus;
    }

    public function proposedByTenantId(): ?TenantId
    {
        return $this->proposedByTenantId;
    }

    public function rejectionReason(): ?string
    {
        return $this->rejectionReason;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function verify(DateTimeImmutable $at): void
    {
        $this->verificationStatus = VerificationStatus::VERIFIED;
        $this->rejectionReason = null;
        $this->updatedAt = $at;
    }

    public function reject(DateTimeImmutable $at, ?string $reason = null): void
    {
        $this->verificationStatus = VerificationStatus::REJECTED;
        $this->rejectionReason = self::normalizeOptionalText($reason, 255, 'El motivo de rechazo');
        $this->updatedAt = $at;
    }

    public function updateDetails(
        string $name,
        string $brand,
        UnitOfMeasure $unitOfMeasure,
        string $baseCategory,
        ?string $imageUrl,
        DateTimeImmutable $at,
        ?string $shortDescription = null,
        ?Barcode $barcode = null,
    ): void {
        if ($barcode !== null) {
            $this->barcode = $barcode;
        }

        $this->name = self::requireNonEmpty($name, 'El nombre del producto maestro no puede estar vacio.');
        $this->brand = self::requireNonEmpty($brand, 'La marca del producto maestro no puede estar vacia.');
        $this->unitOfMeasure = $unitOfMeasure;
        $this->baseCategory = self::requireNonEmpty($baseCategory, 'La categoria base no puede estar vacia.');
        $this->imageUrl = self::normalizeOptionalUrl($imageUrl);
        $this->shortDescription = self::normalizeOptionalText($shortDescription, 180, 'La descripcion corta');
        $this->updatedAt = $at;
    }

    private static function requireNonEmpty(string $value, string $errorMessage): string
    {
        $trimmed = trim($value);

        if ($trimmed === '') {
            throw new InvalidValueException($errorMessage);
        }

        return $trimmed;
    }

    private static function normalizeOptionalText(?string $value, int $maxLength, string $label): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        if (mb_strlen($trimmed) > $maxLength) {
            throw new InvalidValueException(sprintf('%s no puede exceder %d caracteres.', $label, $maxLength));
        }

        return $trimmed;
    }

    private static function normalizeOptionalUrl(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        if (mb_strlen($trimmed) > 255) {
            throw new InvalidValueException('La URL de imagen no puede exceder 255 caracteres.');
        }

        return $trimmed;
    }
}
