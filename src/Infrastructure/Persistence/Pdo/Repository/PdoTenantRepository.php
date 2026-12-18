<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Persistence\Pdo\Repository;

use DateTimeInterface;
use MultiPOS\Domain\Shared\ValueObject\PhoneNumber;
use MultiPOS\Domain\Shared\ValueObject\Rif;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;
use MultiPOS\Domain\Tenancy\Entity\License;
use MultiPOS\Domain\Tenancy\Entity\Tenant;
use MultiPOS\Domain\Tenancy\ValueObject\BankAccountInfo;
use MultiPOS\Domain\Tenancy\ValueObject\FiscalData;
use MultiPOS\Domain\Tenancy\ValueObject\TenantStatus;
use MultiPOS\Domain\Tenancy\ValueObject\ThemeConfig;
use MultiPOS\Domain\Tenancy\ValueObject\TicketConfig;
use MultiPOS\Infrastructure\Persistence\Pdo\RowHydrator;
use PDO;

final readonly class PdoTenantRepository implements TenantRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {}

    public function findById(TenantId $tenantId): ?Tenant
    {
        $stmt = RowHydrator::prepare($this->pdo, 'SELECT * FROM tenants WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $tenantId->value()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return null;
        }

        return $this->hydrate($row);
    }

    public function findByRif(Rif $rif): ?Tenant
    {
        $stmt = RowHydrator::prepare($this->pdo, 'SELECT * FROM tenants WHERE rif = :rif LIMIT 1');
        $stmt->execute(['rif' => $rif->value]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return null;
        }

        return $this->hydrate($row);
    }

    public function findAll(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM tenants ORDER BY created_at DESC');

        if ($stmt === false) {
            return [];
        }

        $tenants = [];

        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $tenants[] = $this->hydrate($row);
        }

        return $tenants;
    }

    public function save(Tenant $tenant): void
    {
        $existing = $this->findById($tenant->id());

        $fiscalJson = (string) json_encode([
            'legal_name' => $tenant->fiscalData()->legalName,
            'rif' => $tenant->fiscalData()->rif->value,
            'fiscal_address' => $tenant->fiscalData()->fiscalAddress,
            'phone' => $tenant->fiscalData()->phone->e164,
        ]);

        $ticketJson = (string) json_encode([
            'header_text' => $tenant->ticketConfig()->headerText,
            'footer_text' => $tenant->ticketConfig()->footerText,
            'show_rif' => $tenant->ticketConfig()->showRif,
            'show_exchange_rate' => $tenant->ticketConfig()->showExchangeRate,
            'paper_width_mm' => $tenant->ticketConfig()->paperWidthMm,
        ]);

        $themeJson = (string) json_encode([
            'primary_color' => $tenant->themeConfig()->primaryColor,
            'logo_url' => $tenant->themeConfig()->logoUrl,
            'dark_mode_enabled' => $tenant->themeConfig()->darkModeEnabled,
        ]);

        $banksJson = (string) json_encode(
            array_map(
                static fn(BankAccountInfo $account): array => [
                    'bank_name' => $account->bankName,
                    'channel' => $account->channel,
                    'holder_name' => $account->holderName,
                    'holder_document' => $account->holderDocument,
                    'account_or_phone' => $account->accountOrPhone,
                ],
                $tenant->bankAccounts(),
            ),
        );

        $params = [
            'id' => $tenant->id()->value(),
            'business_name' => $tenant->businessName(),
            'rif' => $tenant->fiscalData()->rif->value,
            'status' => $tenant->status()->value,
            'license_plan_code' => $tenant->license()->planCode,
            'license_starts_at' => $tenant->license()->startsAt->format(DateTimeInterface::ATOM),
            'license_expires_at' => $tenant->license()->expiresAt->format(DateTimeInterface::ATOM),
            'license_grace_days' => $tenant->license()->gracePeriodDays,
            'license_revoked' => $tenant->license()->revoked ? 1 : 0,
            'fiscal_data_json' => $fiscalJson,
            'ticket_config_json' => $ticketJson,
            'theme_config_json' => $themeJson,
            'bank_accounts_json' => $banksJson,
            'use_manual_exchange_rate' => $tenant->usesManualExchangeRate() ? 1 : 0,
            'created_at' => $tenant->createdAt()->format(DateTimeInterface::ATOM),
        ];

        if ($existing === null) {
            $sql = <<<'SQL'
                INSERT INTO tenants (
                    id, business_name, rif, status,
                    license_plan_code, license_starts_at, license_expires_at, license_grace_days, license_revoked,
                    fiscal_data_json, ticket_config_json, theme_config_json, bank_accounts_json,
                    use_manual_exchange_rate, created_at
                ) VALUES (
                    :id, :business_name, :rif, :status,
                    :license_plan_code, :license_starts_at, :license_expires_at, :license_grace_days, :license_revoked,
                    :fiscal_data_json, :ticket_config_json, :theme_config_json, :bank_accounts_json,
                    :use_manual_exchange_rate, :created_at
                )
            SQL;
            RowHydrator::prepare($this->pdo, $sql)->execute($params);

            return;
        }

        unset($params['created_at']);

        $sql = <<<'SQL'
            UPDATE tenants SET
                business_name = :business_name,
                rif = :rif,
                status = :status,
                license_plan_code = :license_plan_code,
                license_starts_at = :license_starts_at,
                license_expires_at = :license_expires_at,
                license_grace_days = :license_grace_days,
                license_revoked = :license_revoked,
                fiscal_data_json = :fiscal_data_json,
                ticket_config_json = :ticket_config_json,
                theme_config_json = :theme_config_json,
                bank_accounts_json = :bank_accounts_json,
                use_manual_exchange_rate = :use_manual_exchange_rate
            WHERE id = :id
        SQL;
        RowHydrator::prepare($this->pdo, $sql)->execute($params);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Tenant
    {
        $fiscalRaw = RowHydrator::jsonArray($row, 'fiscal_data_json');
        $ticketRaw = RowHydrator::jsonArray($row, 'ticket_config_json');
        $themeRaw = RowHydrator::jsonArray($row, 'theme_config_json');
        $banksRaw = RowHydrator::jsonList($row, 'bank_accounts_json');

        $fiscalData = new FiscalData(
            legalName: is_string($fiscalRaw['legal_name'] ?? null) ? $fiscalRaw['legal_name'] : RowHydrator::string($row, 'business_name'),
            rif: Rif::fromString(is_string($fiscalRaw['rif'] ?? null) ? $fiscalRaw['rif'] : RowHydrator::string($row, 'rif')),
            fiscalAddress: is_string($fiscalRaw['fiscal_address'] ?? null) ? $fiscalRaw['fiscal_address'] : 'Venezuela',
            phone: PhoneNumber::fromString(is_string($fiscalRaw['phone'] ?? null) ? $fiscalRaw['phone'] : '+584120000000'),
        );

        $ticketConfig = new TicketConfig(
            headerText: is_string($ticketRaw['header_text'] ?? null) ? $ticketRaw['header_text'] : '',
            footerText: is_string($ticketRaw['footer_text'] ?? null) ? $ticketRaw['footer_text'] : 'Gracias por su compra',
            showRif: (bool) ($ticketRaw['show_rif'] ?? true),
            showExchangeRate: (bool) ($ticketRaw['show_exchange_rate'] ?? true),
            paperWidthMm: is_int($ticketRaw['paper_width_mm'] ?? null) ? $ticketRaw['paper_width_mm'] : 80,
        );

        $themeConfig = new ThemeConfig(
            primaryColor: is_string($themeRaw['primary_color'] ?? null) ? $themeRaw['primary_color'] : '#0f766e',
            logoUrl: is_string($themeRaw['logo_url'] ?? null) ? $themeRaw['logo_url'] : null,
            darkModeEnabled: (bool) ($themeRaw['dark_mode_enabled'] ?? false),
        );

        $bankAccounts = [];

        foreach ($banksRaw as $item) {
            $bankAccounts[] = new BankAccountInfo(
                bankName: is_string($item['bank_name'] ?? null) ? $item['bank_name'] : 'Banco',
                channel: is_string($item['channel'] ?? null) ? $item['channel'] : 'Pago Movil',
                holderName: is_string($item['holder_name'] ?? null) ? $item['holder_name'] : '',
                holderDocument: is_string($item['holder_document'] ?? null) ? $item['holder_document'] : '',
                accountOrPhone: is_string($item['account_or_phone'] ?? null) ? $item['account_or_phone'] : 'N/A',
            );
        }

        return new Tenant(
            id: TenantId::fromString(RowHydrator::string($row, 'id')),
            businessName: RowHydrator::string($row, 'business_name'),
            status: TenantStatus::from(RowHydrator::string($row, 'status')),
            license: new License(
                planCode: RowHydrator::string($row, 'license_plan_code'),
                startsAt: RowHydrator::dateTime($row, 'license_starts_at'),
                expiresAt: RowHydrator::dateTime($row, 'license_expires_at'),
                gracePeriodDays: RowHydrator::int($row, 'license_grace_days'),
                revoked: RowHydrator::bool($row, 'license_revoked'),
            ),
            fiscalData: $fiscalData,
            ticketConfig: $ticketConfig,
            themeConfig: $themeConfig,
            bankAccounts: $bankAccounts,
            useManualExchangeRate: RowHydrator::bool($row, 'use_manual_exchange_rate'),
            createdAt: RowHydrator::dateTime($row, 'created_at'),
        );
    }
}
