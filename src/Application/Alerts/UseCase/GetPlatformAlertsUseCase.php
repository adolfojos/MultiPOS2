<?php

declare(strict_types=1);

namespace MultiPOS\Application\Alerts\UseCase;

use DateTimeInterface;
use MultiPOS\Application\Alerts\DTO\AlertItemDTO;
use MultiPOS\Application\Alerts\DTO\AlertSummaryDTO;
use MultiPOS\Domain\Catalog\Contract\MasterProductRepositoryInterface;
use MultiPOS\Domain\Catalog\ValueObject\VerificationStatus;
use MultiPOS\Domain\ExchangeRate\Contract\ExchangeRateRepositoryInterface;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;
use MultiPOS\Domain\Tenancy\ValueObject\LicenseStatus;
use MultiPOS\Domain\Tenancy\ValueObject\TenantStatus;

final readonly class GetPlatformAlertsUseCase
{
    public const int LICENSE_EXPIRING_SOON_DAYS = 7;

    public const int BCV_WARNING_HOURS = 24;

    public const int BCV_CRITICAL_HOURS = 72;

    public function __construct(
        private MasterProductRepositoryInterface $masterProductRepository,
        private TenantRepositoryInterface $tenantRepository,
        private ExchangeRateRepositoryInterface $exchangeRateRepository,
        private ClockInterface $clock,
    ) {}

    public function execute(
        ?string $severityFilter = null,
        ?string $categoryFilter = null,
    ): AlertSummaryDTO {
        $now = $this->clock->now();
        $allItems = [];

        $tenants = $this->tenantRepository->findAll();
        $tenantNameMap = [];

        foreach ($tenants as $tenant) {
            $tenantNameMap[$tenant->id()->value()] = $tenant->businessName();
        }

        // 1. Estado de Comercios y Licencias
        $expiringThreshold = $now->modify(sprintf('+%d days', self::LICENSE_EXPIRING_SOON_DAYS));

        foreach ($tenants as $tenant) {
            $license = $tenant->license();
            $licStatus = $license->statusAt($now);

            if ($tenant->status() === TenantStatus::SUSPENDED) {
                $allItems[] = new AlertItemDTO(
                    id: 'plat-susp-' . $tenant->id()->value(),
                    severity: 'CRITICAL',
                    category: 'LICENSES',
                    code: 'TENANT_SUSPENDED',
                    title: sprintf('Comercio suspendido: %s', $tenant->businessName()),
                    subtitle: sprintf(
                        'RIF %s · Plan %s · Operación bloqueada por estado suspendido.',
                        $tenant->fiscalData()->rif->value,
                        $license->planCode,
                    ),
                    badgeLabel: 'Suspendido',
                    occurredAt: $tenant->createdAt()->format(DateTimeInterface::ATOM),
                    entityId: $tenant->id()->value(),
                    actionType: 'ACTIVATE_TENANT',
                    canAct: true,
                    actionPayload: [
                        'tenant_id' => $tenant->id()->value(),
                        'business_name' => $tenant->businessName(),
                        'rif' => $tenant->fiscalData()->rif->value,
                        'status' => $tenant->status()->value,
                        'plan_code' => $license->planCode,
                        'expires_at' => $license->expiresAt->format('Y-m-d'),
                    ],
                );
            }

            if ($licStatus === LicenseStatus::EXPIRED || $licStatus === LicenseStatus::REVOKED) {
                $allItems[] = new AlertItemDTO(
                    id: 'plat-lic-exp-' . $tenant->id()->value(),
                    severity: 'CRITICAL',
                    category: 'LICENSES',
                    code: 'LICENSE_EXPIRED',
                    title: sprintf(
                        'Licencia %s: %s',
                        $licStatus === LicenseStatus::REVOKED ? 'revocada' : 'vencida',
                        $tenant->businessName(),
                    ),
                    subtitle: sprintf(
                        'RIF %s · Plan %s · Venció el %s.',
                        $tenant->fiscalData()->rif->value,
                        $license->planCode,
                        $license->expiresAt->format('Y-m-d'),
                    ),
                    badgeLabel: $licStatus === LicenseStatus::REVOKED ? 'Revocada' : 'Vencida',
                    occurredAt: $license->expiresAt->format(DateTimeInterface::ATOM),
                    entityId: $tenant->id()->value(),
                    actionType: 'RENEW_LICENSE',
                    canAct: true,
                    actionPayload: [
                        'tenant_id' => $tenant->id()->value(),
                        'business_name' => $tenant->businessName(),
                        'plan_code' => $license->planCode,
                        'expires_at' => $license->expiresAt->format('Y-m-d'),
                        'grace_period_days' => $license->gracePeriodDays,
                        'license_status' => $licStatus->value,
                    ],
                );
            } elseif ($licStatus === LicenseStatus::GRACE_PERIOD || $license->expiresAt <= $expiringThreshold) {
                $daysLeft = max(0, (int) $now->diff($license->expiresAt)->days);
                $isGrace = $licStatus === LicenseStatus::GRACE_PERIOD;

                $allItems[] = new AlertItemDTO(
                    id: 'plat-lic-soon-' . $tenant->id()->value(),
                    severity: 'WARNING',
                    category: 'LICENSES',
                    code: 'LICENSE_EXPIRING_SOON',
                    title: sprintf(
                        '%s: %s',
                        $isGrace ? 'Licencia en período de gracia' : 'Licencia próxima a vencer',
                        $tenant->businessName(),
                    ),
                    subtitle: sprintf(
                        'RIF %s · Plan %s · %s (%s).',
                        $tenant->fiscalData()->rif->value,
                        $license->planCode,
                        $isGrace ? 'Venció el ' . $license->expiresAt->format('Y-m-d') : 'Vence el ' . $license->expiresAt->format('Y-m-d'),
                        $isGrace ? sprintf('%d días de gracia', $license->gracePeriodDays) : sprintf('en %d día(s)', $daysLeft),
                    ),
                    badgeLabel: $isGrace ? 'Gracia' : sprintf('En %d d', $daysLeft),
                    occurredAt: $license->expiresAt->format(DateTimeInterface::ATOM),
                    entityId: $tenant->id()->value(),
                    actionType: 'RENEW_LICENSE',
                    canAct: true,
                    actionPayload: [
                        'tenant_id' => $tenant->id()->value(),
                        'business_name' => $tenant->businessName(),
                        'plan_code' => $license->planCode,
                        'expires_at' => $license->expiresAt->format('Y-m-d'),
                        'grace_period_days' => $license->gracePeriodDays,
                        'license_status' => $licStatus->value,
                    ],
                );
            }
        }

        // 2. Curacion pendiente y codigos EAN genericos/invalidos en Catalogo Maestro Global
        $masterProducts = $this->masterProductRepository->search(query: null, status: null, limit: 500, offset: 0);

        foreach ($masterProducts as $mp) {
            if ($mp->verificationStatus() === VerificationStatus::REJECTED) {
                continue;
            }

            $proposerName = $mp->proposedByTenantId() !== null
                ? ($tenantNameMap[$mp->proposedByTenantId()->value()] ?? 'Comercio')
                : 'Plataforma';

            $mpPayload = [
                'master_product_id' => $mp->id()->value,
                'barcode' => $mp->barcode()->value,
                'barcode_is_generic' => $mp->barcode()->isGenericOrInternal(),
                'name' => $mp->name(),
                'brand' => $mp->brand(),
                'base_category' => $mp->baseCategory(),
                'unit_of_measure' => $mp->unitOfMeasure()->value,
                'short_description' => $mp->shortDescription(),
                'image_url' => $mp->imageUrl(),
                'verification_status' => $mp->verificationStatus()->value,
                'proposed_by_tenant_name' => $proposerName,
            ];

            if ($mp->verificationStatus() === VerificationStatus::PENDING) {
                $allItems[] = new AlertItemDTO(
                    id: 'plat-mp-pend-' . $mp->id()->value,
                    severity: 'WARNING',
                    category: 'MASTER_CATALOG',
                    code: 'MASTER_PENDING_CURATION',
                    title: sprintf('Pendiente de curación: %s', $mp->name()),
                    subtitle: sprintf(
                        'EAN %s · %s · %s · Propuesto por %s',
                        $mp->barcode()->value,
                        $mp->brand(),
                        $mp->baseCategory(),
                        $proposerName,
                    ),
                    badgeLabel: 'Pendiente',
                    occurredAt: $mp->updatedAt()->format(DateTimeInterface::ATOM),
                    entityId: $mp->id()->value,
                    actionType: 'CURATE_MASTER_PRODUCT',
                    canAct: true,
                    actionPayload: $mpPayload,
                );
            }

            if ($mp->barcode()->isGenericOrInternal()) {
                $allItems[] = new AlertItemDTO(
                    id: 'plat-mp-ean-' . $mp->id()->value,
                    severity: 'WARNING',
                    category: 'MASTER_CATALOG',
                    code: 'MASTER_GENERIC_OR_INVALID_EAN',
                    title: sprintf('EAN genérico o interno: %s', $mp->name()),
                    subtitle: sprintf(
                        'Código "%s" (%s) · %s · %s. Asigna un EAN/UPC GS1 real si el producto lo posee.',
                        $mp->barcode()->value,
                        $mp->barcode()->classificationLabel(),
                        $mp->brand(),
                        $mp->baseCategory(),
                    ),
                    badgeLabel: 'Sin EAN / Interno',
                    occurredAt: $mp->updatedAt()->format(DateTimeInterface::ATOM),
                    entityId: $mp->id()->value,
                    actionType: 'EDIT_MASTER_EAN',
                    canAct: true,
                    actionPayload: $mpPayload,
                );
            }
        }

        // 3. Tasa de cambio BCV desactualizada o faltante
        $latestBcv = $this->exchangeRateRepository->findLatestGlobalBcv();

        if ($latestBcv === null) {
            $allItems[] = new AlertItemDTO(
                id: 'plat-bcv-missing',
                severity: 'CRITICAL',
                category: 'EXCHANGE_RATE',
                code: 'BCV_RATE_MISSING',
                title: 'Tasa BCV oficial sin registrar',
                subtitle: 'No existe ninguna tasa global USD/VES registrada. Sincroniza con el BCV o fija una tasa de respaldo.',
                badgeLabel: 'Sin tasa',
                occurredAt: $now->format(DateTimeInterface::ATOM),
                entityId: 'bcv-global',
                actionType: 'SYNC_BCV',
                canAct: true,
                actionPayload: [
                    'current_rate' => null,
                    'hours_since_update' => null,
                ],
            );
        } else {
            $diffSeconds = max(0, $now->getTimestamp() - $latestBcv->effectiveAt->getTimestamp());
            $hoursOld = intdiv($diffSeconds, 3600);

            if ($hoursOld >= self::BCV_WARNING_HOURS) {
                $isCritical = $hoursOld >= self::BCV_CRITICAL_HOURS;
                $allItems[] = new AlertItemDTO(
                    id: 'plat-bcv-stale',
                    severity: $isCritical ? 'CRITICAL' : 'WARNING',
                    category: 'EXCHANGE_RATE',
                    code: 'BCV_RATE_STALE',
                    title: sprintf('Tasa BCV sin actualizar hace %d horas', $hoursOld),
                    subtitle: sprintf(
                        'Tasa vigente: Bs. %s por USD (última actualización: %s). Sincroniza para mantener precios exactos.',
                        $latestBcv->rate->toDecimalString(),
                        $latestBcv->effectiveAt->format('Y-m-d H:i'),
                    ),
                    badgeLabel: sprintf('%dh sin sync', $hoursOld),
                    occurredAt: $latestBcv->effectiveAt->format(DateTimeInterface::ATOM),
                    entityId: $latestBcv->id->value,
                    actionType: 'SYNC_BCV',
                    canAct: true,
                    actionPayload: [
                        'current_rate' => $latestBcv->rate->toDecimalString(),
                        'effective_at' => $latestBcv->effectiveAt->format(DateTimeInterface::ATOM),
                        'hours_since_update' => $hoursOld,
                    ],
                );
            }
        }

        usort($allItems, static function (AlertItemDTO $a, AlertItemDTO $b): int {
            $sevA = $a->severity === 'CRITICAL' ? 0 : 1;
            $sevB = $b->severity === 'CRITICAL' ? 0 : 1;

            if ($sevA !== $sevB) {
                return $sevA <=> $sevB;
            }

            return strcmp($b->occurredAt, $a->occurredAt);
        });

        $critical = 0;
        $warning = 0;
        $byCategory = [
            'LICENSES' => 0,
            'MASTER_CATALOG' => 0,
            'EXCHANGE_RATE' => 0,
        ];

        foreach ($allItems as $item) {
            if ($item->severity === 'CRITICAL') {
                ++$critical;
            } else {
                ++$warning;
            }

            $byCategory[$item->category] = ($byCategory[$item->category] ?? 0) + 1;
        }

        $sevNorm = $severityFilter !== null && $severityFilter !== '' ? strtoupper(trim($severityFilter)) : null;
        $catNorm = $categoryFilter !== null && $categoryFilter !== '' ? strtoupper(trim($categoryFilter)) : null;

        $filtered = array_values(array_filter(
            $allItems,
            static function (AlertItemDTO $item) use ($sevNorm, $catNorm): bool {
                if ($sevNorm !== null && $sevNorm !== 'ALL' && $item->severity !== $sevNorm) {
                    return false;
                }

                if ($catNorm !== null && $catNorm !== 'ALL' && $item->category !== $catNorm) {
                    return false;
                }

                return true;
            },
        ));

        return new AlertSummaryDTO(
            scope: 'platform',
            total: count($allItems),
            critical: $critical,
            warning: $warning,
            byCategory: $byCategory,
            items: $filtered,
            generatedAt: $now->format(DateTimeInterface::ATOM),
        );
    }
}
