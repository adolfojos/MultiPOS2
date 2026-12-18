<?php

declare(strict_types=1);

namespace MultiPOS\Application\Tenancy\DTO;

use DateTimeImmutable;
use MultiPOS\Domain\Shared\ValueObject\Email;
use MultiPOS\Domain\Shared\ValueObject\PhoneNumber;
use MultiPOS\Domain\Shared\ValueObject\Rif;

final readonly class RegisterTenantInput
{
    public function __construct(
        public string $businessName,
        public string $legalName,
        public Rif $rif,
        public string $fiscalAddress,
        public PhoneNumber $phone,
        public string $licensePlanCode,
        public DateTimeImmutable $licenseExpiresAt,
        public string $adminFullName,
        public Email $adminEmail,
        public string $adminPlainPassword,
    ) {}
}
