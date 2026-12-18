<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Tenancy\Entity;

use DateTimeImmutable;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\Exception\LicenseExpiredException;
use MultiPOS\Domain\Tenancy\ValueObject\LicenseStatus;

final readonly class License
{
    public function __construct(
        public string $planCode,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $expiresAt,
        public int $gracePeriodDays = 3,
        public bool $revoked = false,
    ) {
        if (trim($this->planCode) === '') {
            throw new InvalidValueException('El codigo de plan de licencia no puede estar vacio.');
        }

        if ($this->startsAt > $this->expiresAt) {
            throw new InvalidValueException('La fecha de inicio de licencia no puede ser posterior al vencimiento.');
        }

        if ($this->gracePeriodDays < 0) {
            throw new InvalidValueException('Los dias de gracia no pueden ser negativos.');
        }
    }

    public function statusAt(DateTimeImmutable $now): LicenseStatus
    {
        if ($this->revoked) {
            return LicenseStatus::REVOKED;
        }

        if ($now <= $this->expiresAt) {
            return LicenseStatus::ACTIVE;
        }

        $graceLimit = $this->expiresAt->modify(sprintf('+%d days', $this->gracePeriodDays));

        if ($now <= $graceLimit) {
            return LicenseStatus::GRACE_PERIOD;
        }

        return LicenseStatus::EXPIRED;
    }

    public function ensureActiveAt(DateTimeImmutable $now): void
    {
        $status = $this->statusAt($now);

        if (!$status->allowsOperation()) {
            throw new LicenseExpiredException(
                sprintf('Licencia en estado %s (vencimiento: %s).', $status->value, $this->expiresAt->format('Y-m-d')),
            );
        }
    }
}
