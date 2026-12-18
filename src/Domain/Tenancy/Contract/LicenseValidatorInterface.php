<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Tenancy\Contract;

use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Tenancy\ValueObject\LicenseStatus;

interface LicenseValidatorInterface
{
    public function validateOrFail(TenantId $tenantId): LicenseStatus;
}
