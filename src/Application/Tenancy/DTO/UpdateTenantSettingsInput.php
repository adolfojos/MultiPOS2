<?php

declare(strict_types=1);

namespace MultiPOS\Application\Tenancy\DTO;

use MultiPOS\Domain\Tenancy\ValueObject\BankAccountInfo;
use MultiPOS\Domain\Tenancy\ValueObject\FiscalData;
use MultiPOS\Domain\Tenancy\ValueObject\ThemeConfig;
use MultiPOS\Domain\Tenancy\ValueObject\TicketConfig;

final readonly class UpdateTenantSettingsInput
{
    /**
     * @param list<BankAccountInfo> $bankAccounts
     */
    public function __construct(
        public string $businessName,
        public FiscalData $fiscalData,
        public TicketConfig $ticketConfig,
        public ThemeConfig $themeConfig,
        public array $bankAccounts,
        public bool $useManualExchangeRate,
    ) {}
}
