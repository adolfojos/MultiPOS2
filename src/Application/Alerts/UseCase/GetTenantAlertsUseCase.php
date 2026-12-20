<?php

declare(strict_types=1);

namespace MultiPOS\Application\Alerts\UseCase;

use DateTimeInterface;
use MultiPOS\Application\Alerts\DTO\AlertItemDTO;
use MultiPOS\Application\Alerts\DTO\AlertSummaryDTO;
use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Domain\Catalog\Contract\MasterProductRepositoryInterface;
use MultiPOS\Domain\Catalog\Entity\MasterProduct;
use MultiPOS\Domain\Inventory\Contract\StockMovementRepositoryInterface;
use MultiPOS\Domain\Inventory\Contract\TenantProductRepositoryInterface;
use MultiPOS\Domain\Inventory\Entity\TenantProduct;
use MultiPOS\Domain\Inventory\ValueObject\StockMovementType;
use MultiPOS\Domain\Receivables\Contract\CreditAccountRepositoryInterface;
use MultiPOS\Domain\Receivables\Contract\CustomerRepositoryInterface;
use MultiPOS\Domain\Receivables\ValueObject\CreditStatus;
use MultiPOS\Domain\Sales\Contract\SaleRepositoryInterface;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\ValueObject\DateRange;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Tenancy\Contract\UserRepositoryInterface;
use MultiPOS\Domain\Tenancy\ValueObject\UserRole;

final readonly class GetTenantAlertsUseCase
{
    public const int CREDIT_DUE_SOON_DAYS = 3;

    public const int CREDIT_LIMIT_NEAR_PERCENT = 85;

    public const int OPERATIONS_WINDOW_DAYS = 7;

    public const int UNUSUAL_ADJUSTMENT_THRESHOLD = 5;

    public function __construct(
        private TenantProductRepositoryInterface $tenantProductRepository,
        private MasterProductRepositoryInterface $masterProductRepository,
        private StockMovementRepositoryInterface $stockMovementRepository,
        private CreditAccountRepositoryInterface $creditAccountRepository,
        private CustomerRepositoryInterface $customerRepository,
        private SaleRepositoryInterface $saleRepository,
        private UserRepositoryInterface $userRepository,
        private GetEffectiveExchangeRateUseCase $getEffectiveExchangeRate,
        private ClockInterface $clock,
    ) {}

    public function execute(
        TenantId $tenantId,
        UserRole $actorRole,
        ?string $severityFilter = null,
        ?string $categoryFilter = null,
    ): AlertSummaryDTO {
        $now = $this->clock->now();
        $isAdmin = $actorRole === UserRole::TENANT_ADMIN;
        $effectiveRate = $this->getEffectiveExchangeRate->execute($tenantId)->rate;

        $products = $this->tenantProductRepository->findAllByTenant($tenantId, onlyActive: true, limit: 500);
        $masterMap = $this->indexMasters($products);
        $productMap = [];

        foreach ($products as $p) {
            $productMap[$p->id()->value] = $p;
        }

        $allItems = [];

        // A. Alertas de Inventario y C. Alertas de Catalogo (precios/margenes/EAN)
        foreach ($products as $product) {
            $master = $product->masterProductId() !== null
                ? ($masterMap[$product->masterProductId()->value] ?? null)
                : null;
            $snapshot = $product->resolveSnapshot($master, $effectiveRate);
            $priceVes = $effectiveRate->convertUsdToVes($product->salePriceUsd());
            $costVes = $effectiveRate->convertUsdToVes($product->costUsd());
            $resolvedBarcode = $product->customBarcode() ?? $master?->barcode();

            // A1. Producto agotado (CRITICAL)
            if ($product->stockQuantity() === 0) {
                $suggestedQty = max(1, ($product->minStockQuantity() > 0 ? $product->minStockQuantity() * 2 : 5));
                $allItems[] = new AlertItemDTO(
                    id: 'inv-oos-' . $product->id()->value,
                    severity: 'CRITICAL',
                    category: 'INVENTORY',
                    code: 'OUT_OF_STOCK',
                    title: sprintf('Agotado: %s', $snapshot->name),
                    subtitle: sprintf(
                        'SKU %s · Stock actual: 0 %s (mín. %d) · Sugerido reponer: +%d',
                        $product->localSku()->value,
                        $snapshot->unitOfMeasure->shortLabel(),
                        $product->minStockQuantity(),
                        $suggestedQty,
                    ),
                    badgeLabel: 'Agotado',
                    occurredAt: $product->updatedAt()->format(DateTimeInterface::ATOM),
                    entityId: $product->id()->value,
                    actionType: 'ADJUST_STOCK',
                    canAct: $isAdmin,
                    actionPayload: [
                        'product_id' => $product->id()->value,
                        'local_sku' => $product->localSku()->value,
                        'name' => $snapshot->name,
                        'stock_quantity' => 0,
                        'min_stock_quantity' => $product->minStockQuantity(),
                        'suggested_restock_qty' => $suggestedQty,
                        'unit_label' => $snapshot->unitOfMeasure->shortLabel(),
                        'cost_usd' => $product->costUsd()->toDecimalString(),
                        'sale_price_usd' => $product->salePriceUsd()->toDecimalString(),
                        'sale_price_ves' => $priceVes->toDecimalString(),
                    ],
                );
            } elseif ($product->stockQuantity() <= $product->minStockQuantity()) {
                // A2. Stock bajo (WARNING)
                $targetStock = max($product->minStockQuantity() * 2, $product->minStockQuantity() + 2);
                $suggestedQty = max(1, $targetStock - $product->stockQuantity());
                $allItems[] = new AlertItemDTO(
                    id: 'inv-low-' . $product->id()->value,
                    severity: 'WARNING',
                    category: 'INVENTORY',
                    code: 'LOW_STOCK',
                    title: sprintf('Stock bajo: %s', $snapshot->name),
                    subtitle: sprintf(
                        'SKU %s · Quedan %d %s vs %d mínimos · Sugerido reponer: +%d',
                        $product->localSku()->value,
                        $product->stockQuantity(),
                        $snapshot->unitOfMeasure->shortLabel(),
                        $product->minStockQuantity(),
                        $suggestedQty,
                    ),
                    badgeLabel: sprintf('%d / %d mín.', $product->stockQuantity(), $product->minStockQuantity()),
                    occurredAt: $product->updatedAt()->format(DateTimeInterface::ATOM),
                    entityId: $product->id()->value,
                    actionType: 'ADJUST_STOCK',
                    canAct: $isAdmin,
                    actionPayload: [
                        'product_id' => $product->id()->value,
                        'local_sku' => $product->localSku()->value,
                        'name' => $snapshot->name,
                        'stock_quantity' => $product->stockQuantity(),
                        'min_stock_quantity' => $product->minStockQuantity(),
                        'suggested_restock_qty' => $suggestedQty,
                        'unit_label' => $snapshot->unitOfMeasure->shortLabel(),
                        'cost_usd' => $product->costUsd()->toDecimalString(),
                        'sale_price_usd' => $product->salePriceUsd()->toDecimalString(),
                        'sale_price_ves' => $priceVes->toDecimalString(),
                    ],
                );
            }

            // C. Alertas de Catalogo (solo Administrador de comercio)
            if ($isAdmin) {
                $editPayload = [
                    'product_id' => $product->id()->value,
                    'local_sku' => $product->localSku()->value,
                    'name' => $snapshot->name,
                    'barcode' => $resolvedBarcode?->value,
                    'cost_usd' => $product->costUsd()->toDecimalString(),
                    'cost_ves' => $costVes->toDecimalString(),
                    'sale_price_usd' => $product->salePriceUsd()->toDecimalString(),
                    'sale_price_ves' => $priceVes->toDecimalString(),
                    'stock_quantity' => $product->stockQuantity(),
                    'min_stock_quantity' => $product->minStockQuantity(),
                    'description' => $snapshot->description,
                    'image_url' => $snapshot->imageUrl,
                    'storage_location' => $snapshot->storageLocation,
                    'is_custom' => $product->isCustomProduct(),
                ];

                if ($product->salePriceUsd()->isZero()) {
                    $allItems[] = new AlertItemDTO(
                        id: 'cat-noprice-' . $product->id()->value,
                        severity: 'CRITICAL',
                        category: 'CATALOG',
                        code: 'MISSING_OR_ZERO_PRICE',
                        title: sprintf('Sin precio de venta: %s', $snapshot->name),
                        subtitle: sprintf(
                            'SKU %s · Precio actual USD 0,00 (Costo USD %s). Configura el precio antes de vender.',
                            $product->localSku()->value,
                            $product->costUsd()->toDecimalString(),
                        ),
                        badgeLabel: 'Precio 0',
                        occurredAt: $product->updatedAt()->format(DateTimeInterface::ATOM),
                        entityId: $product->id()->value,
                        actionType: 'EDIT_PRODUCT',
                        canAct: true,
                        actionPayload: $editPayload,
                    );
                } elseif (!$product->salePriceUsd()->isGreaterThan($product->costUsd())) {
                    $allItems[] = new AlertItemDTO(
                        id: 'cat-margin-' . $product->id()->value,
                        severity: 'CRITICAL',
                        category: 'CATALOG',
                        code: 'NEGATIVE_OR_ZERO_MARGIN',
                        title: sprintf('Margen ≤ 0%%: %s', $snapshot->name),
                        subtitle: sprintf(
                            'SKU %s · Costo USD %s vs Precio USD %s (pérdida o margen nulo).',
                            $product->localSku()->value,
                            $product->costUsd()->toDecimalString(),
                            $product->salePriceUsd()->toDecimalString(),
                        ),
                        badgeLabel: 'Margen ≤ 0%',
                        occurredAt: $product->updatedAt()->format(DateTimeInterface::ATOM),
                        entityId: $product->id()->value,
                        actionType: 'EDIT_PRODUCT',
                        canAct: true,
                        actionPayload: $editPayload,
                    );
                }

                if ($resolvedBarcode === null || $resolvedBarcode->isGenericOrInternal()) {
                    $allItems[] = new AlertItemDTO(
                        id: 'cat-noean-' . $product->id()->value,
                        severity: 'WARNING',
                        category: 'CATALOG',
                        code: 'MISSING_BARCODE_OR_INTERNAL',
                        title: sprintf('Sin código EAN válido: %s', $snapshot->name),
                        subtitle: sprintf(
                            'SKU %s · %s. Completa el EAN/UPC para agilizar el escaneo en caja.',
                            $product->localSku()->value,
                            $resolvedBarcode === null ? 'Sin código de barras asignado' : 'Código interno/genérico (' . $resolvedBarcode->value . ')',
                        ),
                        badgeLabel: 'Sin EAN',
                        occurredAt: $product->updatedAt()->format(DateTimeInterface::ATOM),
                        entityId: $product->id()->value,
                        actionType: 'EDIT_PRODUCT',
                        canAct: true,
                        actionPayload: $editPayload,
                    );
                }
            }
        }

        // B. Alertas de Finanzas y Cobranza
        $customers = $this->customerRepository->findAllByTenant($tenantId, limit: 500, includeInactive: false);
        $customerMap = [];

        foreach ($customers as $c) {
            $customerMap[$c->id()->value] = $c;
        }

        $creditAccounts = $this->creditAccountRepository->findByTenant($tenantId, limit: 500);
        $recentSales = $this->saleRepository->findByTenant($tenantId, limit: 300);
        $saleMap = [];

        foreach ($recentSales as $s) {
            $saleMap[$s->id()->value] = $s;
        }

        /** @var array<string, int> $debtByCustomerCents */
        $debtByCustomerCents = [];
        /** @var array<string, int> $openCountByCustomer */
        $openCountByCustomer = [];
        $dueSoonLimit = $now->modify(sprintf('+%d days', self::CREDIT_DUE_SOON_DAYS));

        foreach ($creditAccounts as $account) {
            if ($account->balanceUsd()->isZero()) {
                continue;
            }

            $custId = $account->customerId()->value;
            $debtByCustomerCents[$custId] = ($debtByCustomerCents[$custId] ?? 0) + $account->balanceUsd()->amountCents;
            $openCountByCustomer[$custId] = ($openCountByCustomer[$custId] ?? 0) + 1;

            $customer = $customerMap[$custId] ?? $this->customerRepository->findById($tenantId, $account->customerId());
            $sale = $saleMap[$account->saleId()->value] ?? $this->saleRepository->findById($tenantId, $account->saleId());
            $customerName = $customer?->fullName() ?? 'Cliente';
            $customerDoc = $customer?->documentId() ?? '';
            $invoice = $sale?->invoiceNumber() ?? ('CR-' . substr($account->id()->value, 0, 8));
            $balanceBim = $account->balanceAtRate($effectiveRate);
            $effectiveStatus = $account->effectiveStatusAt($now);

            $creditPayload = [
                'credit_account_id' => $account->id()->value,
                'sale_id' => $account->saleId()->value,
                'invoice_number' => $invoice,
                'customer_id' => $custId,
                'customer_name' => $customerName,
                'customer_document' => $customerDoc,
                'has_whatsapp' => $customer?->hasWhatsApp() ?? false,
                'whatsapp_phone' => $customer?->whatsappPhone()?->e164,
                'balance_usd' => $account->balanceUsd()->toDecimalString(),
                'balance_ves' => $balanceBim->ves->toDecimalString(),
                'original_usd' => $account->originalAmountUsd()->toDecimalString(),
                'due_date' => $account->dueDate()->format('Y-m-d'),
                'current_bcv_rate' => $effectiveRate->toDecimalString(),
                'sale_applied_rate' => $sale?->appliedRate()->toDecimalString(),
            ];

            if ($effectiveStatus === CreditStatus::OVERDUE) {
                $daysOverdue = max(1, (int) $account->dueDate()->diff($now)->days);
                $allItems[] = new AlertItemDTO(
                    id: 'fin-overdue-' . $account->id()->value,
                    severity: 'CRITICAL',
                    category: 'FINANCES',
                    code: 'CREDIT_OVERDUE',
                    title: sprintf('Crédito vencido: %s', $customerName),
                    subtitle: sprintf(
                        '%s · Saldo USD %s (Bs. %s) · Venció el %s (%d día(s) de mora)',
                        $invoice,
                        $account->balanceUsd()->toDecimalString(),
                        $balanceBim->ves->toDecimalString(),
                        $account->dueDate()->format('Y-m-d'),
                        $daysOverdue,
                    ),
                    badgeLabel: sprintf('%d d mora', $daysOverdue),
                    occurredAt: $account->dueDate()->format(DateTimeInterface::ATOM),
                    entityId: $account->id()->value,
                    actionType: 'CREDIT_PAYMENT',
                    canAct: true,
                    actionPayload: $creditPayload,
                );
            } elseif ($account->dueDate() <= $dueSoonLimit) {
                $daysRemaining = max(0, (int) $now->diff($account->dueDate())->days);
                $allItems[] = new AlertItemDTO(
                    id: 'fin-duesoon-' . $account->id()->value,
                    severity: 'WARNING',
                    category: 'FINANCES',
                    code: 'CREDIT_DUE_SOON',
                    title: sprintf('Por vencer: %s', $customerName),
                    subtitle: sprintf(
                        '%s · Saldo USD %s (Bs. %s) · Vence el %s (%s)',
                        $invoice,
                        $account->balanceUsd()->toDecimalString(),
                        $balanceBim->ves->toDecimalString(),
                        $account->dueDate()->format('Y-m-d'),
                        $daysRemaining === 0 ? 'hoy' : sprintf('en %d día(s)', $daysRemaining),
                    ),
                    badgeLabel: $daysRemaining === 0 ? 'Vence hoy' : sprintf('En %d d', $daysRemaining),
                    occurredAt: $account->dueDate()->format(DateTimeInterface::ATOM),
                    entityId: $account->id()->value,
                    actionType: 'CREDIT_PAYMENT',
                    canAct: true,
                    actionPayload: $creditPayload,
                );
            }
        }

        // B3. Clientes que alcanzaron o estan cerca de su limite de credito
        foreach ($customers as $customer) {
            $limit = $customer->creditLimitUsd();

            if ($limit === null || !$limit->isPositive()) {
                continue;
            }

            $openDebtCents = $debtByCustomerCents[$customer->id()->value] ?? 0;

            if ($openDebtCents <= 0) {
                continue;
            }

            $debtMoney = Money::usd($openDebtCents);
            $debtVes = $effectiveRate->convertUsdToVes($debtMoney);
            $pct = (int) round(($openDebtCents / $limit->amountCents) * 100);
            $basePayload = [
                'customer_id' => $customer->id()->value,
                'customer_name' => $customer->fullName(),
                'customer_document' => $customer->documentId(),
                'has_whatsapp' => $customer->hasWhatsApp(),
                'whatsapp_phone' => $customer->whatsappPhone()?->e164,
                'open_debt_usd' => $debtMoney->toDecimalString(),
                'open_debt_ves' => $debtVes->toDecimalString(),
                'credit_limit_usd' => $limit->toDecimalString(),
                'usage_percent' => $pct,
                'open_accounts_count' => $openCountByCustomer[$customer->id()->value] ?? 0,
            ];

            if ($openDebtCents >= $limit->amountCents) {
                $allItems[] = new AlertItemDTO(
                    id: 'fin-limit-max-' . $customer->id()->value,
                    severity: 'CRITICAL',
                    category: 'FINANCES',
                    code: 'CREDIT_LIMIT_EXCEEDED',
                    title: sprintf('Límite de crédito alcanzado: %s', $customer->fullName()),
                    subtitle: sprintf(
                        '%s · Deuda USD %s / Límite USD %s (%d%% utilizado)',
                        $customer->documentId(),
                        $debtMoney->toDecimalString(),
                        $limit->toDecimalString(),
                        $pct,
                    ),
                    badgeLabel: sprintf('%d%% límite', $pct),
                    occurredAt: $now->format(DateTimeInterface::ATOM),
                    entityId: $customer->id()->value,
                    actionType: 'CUSTOMER_STATEMENT',
                    canAct: true,
                    actionPayload: $basePayload,
                );
            } elseif ($pct >= self::CREDIT_LIMIT_NEAR_PERCENT) {
                $allItems[] = new AlertItemDTO(
                    id: 'fin-limit-near-' . $customer->id()->value,
                    severity: 'WARNING',
                    category: 'FINANCES',
                    code: 'CREDIT_LIMIT_NEAR',
                    title: sprintf('Cerca del límite de crédito: %s', $customer->fullName()),
                    subtitle: sprintf(
                        '%s · Deuda USD %s / Límite USD %s (%d%% utilizado)',
                        $customer->documentId(),
                        $debtMoney->toDecimalString(),
                        $limit->toDecimalString(),
                        $pct,
                    ),
                    badgeLabel: sprintf('%d%% límite', $pct),
                    occurredAt: $now->format(DateTimeInterface::ATOM),
                    entityId: $customer->id()->value,
                    actionType: 'CUSTOMER_STATEMENT',
                    canAct: true,
                    actionPayload: $basePayload,
                );
            }
        }

        // D. Alertas de Operacion y Auditoria (solo Administrador de comercio)
        if ($isAdmin) {
            $opsStart = $now->modify(sprintf('-%d days', self::OPERATIONS_WINDOW_DAYS));
            $opsRange = new DateRange($opsStart, $now->modify('+1 minute'));

            $users = $this->userRepository->findByTenant($tenantId);
            $userMap = [];

            foreach ($users as $u) {
                $userMap[$u->id()->value] = $u->fullName();
            }

            // D1. Ventas anuladas en los ultimos 7 dias
            foreach ($recentSales as $sale) {
                if (!$sale->isVoided()) {
                    continue;
                }

                $voidedAt = $sale->voidedAt() ?? $sale->createdAt();

                if ($voidedAt < $opsStart) {
                    continue;
                }

                $customerObj = $sale->customerId() !== null ? ($customerMap[$sale->customerId()->value] ?? null) : null;
                $customerName = $customerObj !== null
                    ? $customerObj->fullName()
                    : ($sale->customerId() !== null ? 'Cliente registrado' : 'Consumidor final');
                $actorName = $sale->voidedByUserId() !== null
                    ? ($userMap[$sale->voidedByUserId()->value] ?? 'Administrador')
                    : 'Administrador';

                $allItems[] = new AlertItemDTO(
                    id: 'ops-void-' . $sale->id()->value,
                    severity: 'WARNING',
                    category: 'OPERATIONS',
                    code: 'RECENT_VOIDED_SALE',
                    title: sprintf('Venta anulada: %s', $sale->invoiceNumber()),
                    subtitle: sprintf(
                        'USD %s (Bs. %s) · %s · Por %s · Motivo: %s',
                        $sale->totalUsd()->toDecimalString(),
                        $sale->totalVes()->toDecimalString(),
                        $customerName,
                        $actorName,
                        $sale->voidReason() ?? 'Sin motivo registrado',
                    ),
                    badgeLabel: 'Anulación',
                    occurredAt: $voidedAt->format(DateTimeInterface::ATOM),
                    entityId: $sale->id()->value,
                    actionType: 'VIEW_SALE',
                    canAct: true,
                    actionPayload: [
                        'sale_id' => $sale->id()->value,
                        'invoice_number' => $sale->invoiceNumber(),
                        'total_usd' => $sale->totalUsd()->toDecimalString(),
                        'total_ves' => $sale->totalVes()->toDecimalString(),
                        'void_reason' => $sale->voidReason(),
                    ],
                );
            }

            // D2. Ajustes manuales de stock inusuales (salidas manuales o |delta| >= 5 en ultimos 7 dias)
            $recentMovements = $this->stockMovementRepository->findRecentByTenant($tenantId, $opsRange, limit: 80);

            foreach ($recentMovements as $mov) {
                $isUnusual = $mov->type === StockMovementType::MANUAL_OUT
                    || ($mov->type === StockMovementType::ADJUSTMENT
                        && ($mov->quantityDelta < 0 || abs($mov->quantityDelta) >= self::UNUSUAL_ADJUSTMENT_THRESHOLD));

                if (!$isUnusual) {
                    continue;
                }

                $prod = $productMap[$mov->tenantProductId->value] ?? null;
                $prodName = $prod !== null
                    ? $prod->resolveSnapshot(
                        $prod->masterProductId() !== null ? ($masterMap[$prod->masterProductId()->value] ?? null) : null,
                        $effectiveRate,
                    )->name
                    : 'Producto';
                $sku = $prod?->localSku()->value ?? '';
                $actorName = $userMap[$mov->performedByUserId->value] ?? 'Usuario';
                $deltaLabel = $mov->quantityDelta > 0 ? '+' . $mov->quantityDelta : (string) $mov->quantityDelta;

                $allItems[] = new AlertItemDTO(
                    id: 'ops-adj-' . $mov->id->value,
                    severity: 'WARNING',
                    category: 'OPERATIONS',
                    code: 'UNUSUAL_STOCK_ADJUSTMENT',
                    title: sprintf('%s (%s): %s', $mov->type->label(), $deltaLabel, $prodName),
                    subtitle: sprintf(
                        '%sStock %d → %d · Por %s · %s',
                        $sku !== '' ? 'SKU ' . $sku . ' · ' : '',
                        $mov->previousStock(),
                        $mov->resultingStock,
                        $actorName,
                        $mov->notes,
                    ),
                    badgeLabel: $deltaLabel . ' und.',
                    occurredAt: $mov->createdAt->format(DateTimeInterface::ATOM),
                    entityId: $mov->tenantProductId->value,
                    actionType: 'VIEW_KARDEX',
                    canAct: true,
                    actionPayload: [
                        'product_id' => $mov->tenantProductId->value,
                        'product_name' => $prodName,
                        'local_sku' => $sku,
                        'movement_type' => $mov->type->value,
                        'quantity_delta' => $mov->quantityDelta,
                        'resulting_stock' => $mov->resultingStock,
                        'notes' => $mov->notes,
                    ],
                );
            }
        }

        return $this->summarizeAndFilter('tenant', $allItems, $isAdmin, $severityFilter, $categoryFilter, $now->format(DateTimeInterface::ATOM));
    }

    /**
     * @param list<TenantProduct> $products
     * @return array<string, MasterProduct>
     */
    private function indexMasters(array $products): array
    {
        $map = [];

        foreach ($products as $p) {
            $mid = $p->masterProductId();

            if ($mid !== null && !isset($map[$mid->value])) {
                $master = $this->masterProductRepository->findById($mid);

                if ($master !== null) {
                    $map[$mid->value] = $master;
                }
            }
        }

        return $map;
    }

    /**
     * @param list<AlertItemDTO> $allItems
     */
    private function summarizeAndFilter(
        string $scope,
        array $allItems,
        bool $isAdmin,
        ?string $severityFilter,
        ?string $categoryFilter,
        string $generatedAt,
    ): AlertSummaryDTO {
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
            'INVENTORY' => 0,
            'FINANCES' => 0,
        ];

        if ($isAdmin) {
            $byCategory['CATALOG'] = 0;
            $byCategory['OPERATIONS'] = 0;
        }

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
            scope: $scope,
            total: count($allItems),
            critical: $critical,
            warning: $warning,
            byCategory: $byCategory,
            items: $filtered,
            generatedAt: $generatedAt,
        );
    }
}
