<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Tenancy\Entity;

use DateTimeImmutable;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Tenancy\ValueObject\BankAccountInfo;
use MultiPOS\Domain\Tenancy\ValueObject\FiscalData;
use MultiPOS\Domain\Tenancy\ValueObject\TenantStatus;
use MultiPOS\Domain\Tenancy\ValueObject\ThemeConfig;
use MultiPOS\Domain\Tenancy\ValueObject\TicketConfig;

final class Tenant
{
    private string $businessName;

    /**
     * @param list<BankAccountInfo> $bankAccounts
     */
    public function __construct(
        private readonly TenantId $id,
        string $businessName,
        private TenantStatus $status,
        private License $license,
        private FiscalData $fiscalData,
        private TicketConfig $ticketConfig,
        private ThemeConfig $themeConfig,
        private array $bankAccounts,
        private bool $useManualExchangeRate,
        private readonly DateTimeImmutable $createdAt,
    ) {
        $trimmed = trim($businessName);

        if ($trimmed === '') {
            throw new InvalidValueException('El nombre comercial del comercio no puede estar vacio.');
        }

        $this->businessName = $trimmed;
    }

    public function id(): TenantId
    {
        return $this->id;
    }

    public function businessName(): string
    {
        return $this->businessName;
    }

    public function status(): TenantStatus
    {
        return $this->status;
    }

    public function license(): License
    {
        return $this->license;
    }

    public function fiscalData(): FiscalData
    {
        return $this->fiscalData;
    }

    public function ticketConfig(): TicketConfig
    {
        return $this->ticketConfig;
    }

    public function themeConfig(): ThemeConfig
    {
        return $this->themeConfig;
    }

    /**
     * @return list<BankAccountInfo>
     */
    public function bankAccounts(): array
    {
        return $this->bankAccounts;
    }

    public function usesManualExchangeRate(): bool
    {
        return $this->useManualExchangeRate;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function ensureOperationalAt(DateTimeImmutable $now): void
    {
        if (!$this->status->allowsOperation()) {
            throw new InvalidValueException('El comercio se encuentra suspendido.');
        }

        $this->license->ensureActiveAt($now);
    }

    /**
     * @param list<BankAccountInfo> $bankAccounts
     */
    public function updateSettings(
        string $businessName,
        FiscalData $fiscalData,
        TicketConfig $ticketConfig,
        ThemeConfig $themeConfig,
        array $bankAccounts,
        bool $useManualExchangeRate,
    ): void {
        $trimmed = trim($businessName);

        if ($trimmed === '') {
            throw new InvalidValueException('El nombre comercial no puede estar vacio.');
        }

        $this->businessName = $trimmed;
        $this->fiscalData = $fiscalData;
        $this->ticketConfig = $ticketConfig;
        $this->themeConfig = $themeConfig;
        $this->bankAccounts = $bankAccounts;
        $this->useManualExchangeRate = $useManualExchangeRate;
    }

    public function setUseManualExchangeRate(bool $enabled): void
    {
        $this->useManualExchangeRate = $enabled;
    }

    public function renewLicense(License $newLicense): void
    {
        $this->license = $newLicense;
    }

    public function suspend(): void
    {
        $this->status = TenantStatus::SUSPENDED;
    }

    public function activate(): void
    {
        $this->status = TenantStatus::ACTIVE;
    }

    public function changeStatus(TenantStatus $status): void
    {
        $this->status = $status;
    }

    public function updatePlatformProfile(string $businessName, FiscalData $fiscalData): void
    {
        $trimmed = trim($businessName);

        if ($trimmed === '') {
            throw new InvalidValueException('El nombre comercial no puede estar vacio.');
        }

        $this->businessName = $trimmed;
        $this->fiscalData = $fiscalData;
    }
}
