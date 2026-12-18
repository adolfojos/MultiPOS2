<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http;

use DateTimeImmutable;
use DateTimeInterface;
use MultiPOS\Application\Catalog\DTO\MasterCatalogCountsDTO;
use MultiPOS\Application\Inventory\DTO\InventoryListItemDTO;
use MultiPOS\Application\Inventory\DTO\InventorySummaryDTO;
use MultiPOS\Application\Inventory\DTO\StockMovementDetailDTO;
use MultiPOS\Application\Receivables\DTO\CreditAccountListItemDTO;
use MultiPOS\Application\Receivables\DTO\CreditAccountSummaryDTO;
use MultiPOS\Application\Receivables\DTO\CustomerCreditRecordDTO;
use MultiPOS\Application\Receivables\DTO\CustomerPortfolioItemDTO;
use MultiPOS\Application\Sales\DTO\SaleHistoryItemDTO;
use MultiPOS\Application\Sales\DTO\SaleHistorySummaryDTO;
use MultiPOS\Application\Tenancy\DTO\UserListSummaryDTO;
use MultiPOS\Domain\Analytics\Entity\AuditLog;
use MultiPOS\Domain\Analytics\ValueObject\CashFlowSummary;
use MultiPOS\Domain\Analytics\ValueObject\DailyMetrics;
use MultiPOS\Domain\Analytics\ValueObject\InventoryValuation;
use MultiPOS\Domain\Analytics\ValueObject\PaymentMethodBreakdown;
use MultiPOS\Domain\Catalog\Entity\MasterProduct;
use MultiPOS\Domain\Inventory\ValueObject\ResolvedProductSnapshot;
use MultiPOS\Domain\Receivables\Entity\CreditAccount;
use MultiPOS\Domain\Receivables\Entity\CreditPayment;
use MultiPOS\Domain\Receivables\Entity\Customer;
use MultiPOS\Domain\Sales\Entity\Payment;
use MultiPOS\Domain\Sales\Entity\Sale;
use MultiPOS\Domain\Sales\Entity\SaleItem;
use MultiPOS\Domain\Shared\ValueObject\BimonetaryAmount;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Tenancy\Entity\Tenant;
use MultiPOS\Domain\Tenancy\Entity\User;
use MultiPOS\Domain\Tenancy\ValueObject\BankAccountInfo;

final readonly class JsonResponder
{
    /**
     * @param array<string, mixed> $meta
     */
    public static function ok(mixed $data, int $statusCode = 200, array $meta = []): Response
    {
        $payload = ['data' => $data];

        if ($meta !== []) {
            $payload['meta'] = $meta;
        }

        return Response::json($payload, $statusCode);
    }

    public static function error(string $code, string $message, int $statusCode): Response
    {
        return Response::json([
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ], $statusCode);
    }

    /**
     * @return array<string, mixed>
     */
    public static function bimonetary(BimonetaryAmount $amount): array
    {
        return [
            'usd' => $amount->usd->toDecimalString(),
            'usd_cents' => $amount->usd->amountCents,
            'ves' => $amount->ves->toDecimalString(),
            'ves_cents' => $amount->ves->amountCents,
            'rate' => $amount->rate->toDecimalString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function tenant(Tenant $tenant, DateTimeImmutable $now): array
    {
        return [
            'id' => $tenant->id()->value(),
            'business_name' => $tenant->businessName(),
            'status' => $tenant->status()->value,
            'use_manual_exchange_rate' => $tenant->usesManualExchangeRate(),
            'license' => [
                'plan_code' => $tenant->license()->planCode,
                'status' => $tenant->license()->statusAt($now)->value,
                'starts_at' => $tenant->license()->startsAt->format(DateTimeInterface::ATOM),
                'expires_at' => $tenant->license()->expiresAt->format(DateTimeInterface::ATOM),
                'grace_period_days' => $tenant->license()->gracePeriodDays,
            ],
            'fiscal_data' => [
                'legal_name' => $tenant->fiscalData()->legalName,
                'rif' => $tenant->fiscalData()->rif->value,
                'fiscal_address' => $tenant->fiscalData()->fiscalAddress,
                'phone' => $tenant->fiscalData()->phone->e164,
            ],
            'ticket_config' => [
                'header_text' => $tenant->ticketConfig()->headerText,
                'footer_text' => $tenant->ticketConfig()->footerText,
                'show_rif' => $tenant->ticketConfig()->showRif,
                'show_exchange_rate' => $tenant->ticketConfig()->showExchangeRate,
                'paper_width_mm' => $tenant->ticketConfig()->paperWidthMm,
            ],
            'theme_config' => [
                'primary_color' => $tenant->themeConfig()->primaryColor,
                'logo_url' => $tenant->themeConfig()->logoUrl,
                'dark_mode_enabled' => $tenant->themeConfig()->darkModeEnabled,
            ],
            'bank_accounts' => array_map(
                static fn(BankAccountInfo $b): array => [
                    'bank_name' => $b->bankName,
                    'channel' => $b->channel,
                    'holder_name' => $b->holderName,
                    'holder_document' => $b->holderDocument,
                    'account_or_phone' => $b->accountOrPhone,
                ],
                $tenant->bankAccounts(),
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function user(User $user, ?string $tenantName = null): array
    {
        return [
            'id' => $user->id()->value,
            'tenant_id' => $user->tenantId()?->value(),
            'tenant_name' => $tenantName,
            'full_name' => $user->fullName(),
            'email' => $user->email()->value,
            'role' => $user->role()->value,
            'role_label' => $user->role()->label(),
            'active' => $user->isActive(),
            'created_at' => $user->createdAt()->format(DateTimeInterface::ATOM),
            'last_login_at' => $user->lastLoginAt()?->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * @return array<string, int>
     */
    public static function userSummary(UserListSummaryDTO $summary): array
    {
        return [
            'total' => $summary->total,
            'active' => $summary->active,
            'inactive' => $summary->inactive,
            'super_admins' => $summary->superAdmins,
            'tenant_admins' => $summary->tenantAdmins,
            'sellers' => $summary->sellers,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function masterProduct(MasterProduct $product, ?string $proposedByTenantName = null): array
    {
        return [
            'id' => $product->id()->value,
            'barcode' => $product->barcode()->value,
            'barcode_is_generic' => $product->barcode()->isGenericOrInternal(),
            'barcode_status' => $product->barcode()->classification(),
            'barcode_status_label' => $product->barcode()->classificationLabel(),
            'name' => $product->name(),
            'brand' => $product->brand(),
            'unit_of_measure' => $product->unitOfMeasure()->value,
            'unit_label' => $product->unitOfMeasure()->shortLabel(),
            'unit_display_label' => $product->unitOfMeasure()->displayLabel(),
            'base_category' => $product->baseCategory(),
            'short_description' => $product->shortDescription(),
            'image_url' => $product->imageUrl(),
            'verification_status' => $product->verificationStatus()->value,
            'proposed_by_tenant_id' => $product->proposedByTenantId()?->value(),
            'proposed_by_tenant_name' => $proposedByTenantName,
            'rejection_reason' => $product->rejectionReason(),
            'created_at' => $product->createdAt()->format(DateTimeInterface::ATOM),
            'updated_at' => $product->updatedAt()->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * @return array<string, int>
     */
    public static function masterCatalogCounts(MasterCatalogCountsDTO $counts): array
    {
        return [
            'all' => $counts->all,
            'verified' => $counts->verified,
            'pending' => $counts->pending,
            'rejected' => $counts->rejected,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function productSnapshot(ResolvedProductSnapshot $s): array
    {
        return [
            'id' => $s->tenantProductId->value,
            'tenant_id' => $s->tenantId->value(),
            'master_product_id' => $s->masterProductId?->value,
            'is_custom_product' => $s->isCustomProduct,
            'local_sku' => $s->localSku->value,
            'barcode' => $s->barcode?->value,
            'name' => $s->name,
            'brand' => $s->brand,
            'unit_of_measure' => $s->unitOfMeasure->value,
            'unit_label' => $s->unitOfMeasure->shortLabel(),
            'unit_display_label' => $s->unitOfMeasure->displayLabel(),
            'category' => $s->category,
            'description' => $s->description,
            'storage_location' => $s->storageLocation,
            'image_url' => $s->imageUrl,
            'cost' => self::bimonetary($s->cost),
            'profit_margin_percent' => $s->profitMargin->toDecimalString(),
            'sale_price' => self::bimonetary($s->salePrice),
            'stock_quantity' => $s->stockQuantity,
            'min_stock_quantity' => $s->minStockQuantity,
            'low_stock' => $s->lowStock,
            'active' => $s->active,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function stockMovementDetail(StockMovementDetailDTO $detail): array
    {
        $m = $detail->movement;

        return [
            'id' => $m->id->value,
            'tenant_product_id' => $m->tenantProductId->value,
            'movement_type' => $m->type->value,
            'movement_label' => $m->type->label(),
            'previous_stock' => $m->previousStock(),
            'quantity_delta' => $m->quantityDelta,
            'resulting_stock' => $m->resultingStock,
            'reference_id' => $m->referenceId?->value,
            'invoice_number' => $detail->invoiceNumber,
            'performed_by_user_id' => $m->performedByUserId->value,
            'performed_by_name' => $detail->performedByName ?? 'Usuario',
            'notes' => $m->notes,
            'created_at' => $m->createdAt->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function inventoryListItem(InventoryListItemDTO $item): array
    {
        $base = self::productSnapshot($item->snapshot);
        $base['last_movement'] = $item->lastMovement !== null
            ? self::stockMovementDetail($item->lastMovement)
            : null;

        return $base;
    }

    /**
     * @return array<string, int>
     */
    public static function inventorySummary(InventorySummaryDTO $summary): array
    {
        return [
            'total_count' => $summary->totalCount,
            'optimal_count' => $summary->optimalCount,
            'low_stock_count' => $summary->lowStockCount,
            'out_of_stock_count' => $summary->outOfStockCount,
            'attention_count' => $summary->lowStockCount + $summary->outOfStockCount,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function sale(Sale $sale): array
    {
        return [
            'id' => $sale->id()->value,
            'tenant_id' => $sale->tenantId()->value(),
            'seller_user_id' => $sale->sellerUserId()->value,
            'customer_id' => $sale->customerId()?->value,
            'invoice_number' => $sale->invoiceNumber(),
            'status' => $sale->status()->value,
            'applied_rate' => $sale->appliedRate()->toDecimalString(),
            'total_usd' => $sale->totalUsd()->toDecimalString(),
            'total_ves' => $sale->totalVes()->toDecimalString(),
            'total_cost_usd' => $sale->totalCostUsd()->toDecimalString(),
            'gross_profit_usd' => $sale->grossProfitUsd()->toDecimalString(),
            'credit_usd' => $sale->creditUsd()->toDecimalString(),
            'change_usd' => $sale->changeUsd()->toDecimalString(),
            'created_at' => $sale->createdAt()->format(DateTimeInterface::ATOM),
            'voided_at' => $sale->voidedAt()?->format(DateTimeInterface::ATOM),
            'void_reason' => $sale->voidReason(),
            'items' => array_map(
                static fn(SaleItem $i): array => [
                    'id' => $i->id->value,
                    'tenant_product_id' => $i->tenantProductId->value,
                    'sku' => $i->skuSnapshot->value,
                    'name' => $i->productNameSnapshot,
                    'quantity' => $i->quantity,
                    'unit_price_usd' => $i->unitPriceUsd->toDecimalString(),
                    'unit_price_ves' => $i->unitPriceVes->toDecimalString(),
                    'line_total_usd' => $i->lineTotalUsd()->toDecimalString(),
                    'line_total_ves' => $i->lineTotalVes()->toDecimalString(),
                ],
                $sale->items(),
            ),
            'payments' => array_map(
                static fn(Payment $p): array => [
                    'id' => $p->id->value,
                    'method' => $p->method->value,
                    'method_label' => $p->method->label(),
                    'currency' => $p->amount->currency->value,
                    'amount' => $p->amount->toDecimalString(),
                    'equivalent_usd' => $p->equivalentUsd->toDecimalString(),
                    'reference' => $p->reference,
                ],
                $sale->payments(),
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function saleHistoryItem(SaleHistoryItemDTO $item): array
    {
        $base = self::sale($item->sale);
        $base['customer'] = $item->customer !== null ? [
            'id' => $item->customer->id()->value,
            'full_name' => $item->customer->fullName(),
            'document_id' => $item->customer->documentId(),
            'whatsapp_phone' => $item->customer->whatsappPhone()?->e164,
        ] : null;
        $base['sale_condition'] = $item->saleCondition;
        $base['payment_summary'] = $item->paymentSummary;
        $base['credit_info'] = $item->creditAccount !== null ? [
            'credit_account_id' => $item->creditAccount->id()->value,
            'status' => $item->creditStatus?->value,
            'balance_usd' => $item->creditBalanceUsd?->toDecimalString(),
            'due_date' => $item->creditAccount->dueDate()->format(DateTimeInterface::ATOM),
        ] : null;

        return $base;
    }

    /**
     * @return array<string, mixed>
     */
    public static function saleHistorySummary(SaleHistorySummaryDTO $s): array
    {
        return [
            'total_count' => $s->totalCount,
            'completed_count' => $s->completedCount,
            'voided_count' => $s->voidedCount,
            'credit_count' => $s->creditCount,
            'cash_count' => $s->cashCount,
            'completed_total_usd' => $s->completedTotalUsd->toDecimalString(),
            'completed_total_usd_cents' => $s->completedTotalUsd->amountCents,
            'completed_total_ves' => $s->completedTotalVes->toDecimalString(),
            'completed_total_ves_cents' => $s->completedTotalVes->amountCents,
            'voided_total_usd' => $s->voidedTotalUsd->toDecimalString(),
            'voided_total_ves' => $s->voidedTotalVes->toDecimalString(),
            'credit_total_usd' => $s->creditTotalUsd->toDecimalString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function customer(Customer $customer): array
    {
        return [
            'id' => $customer->id()->value,
            'full_name' => $customer->fullName(),
            'document_id' => $customer->documentId(),
            'whatsapp_phone' => $customer->whatsappPhone()?->e164,
            'whatsapp_digits' => $customer->whatsappPhone()?->toWhatsAppDigits(),
            'email' => $customer->email()?->value,
            'credit_limit_usd' => $customer->creditLimitUsd()?->toDecimalString(),
            'credit_limit_usd_cents' => $customer->creditLimitUsd()?->amountCents,
            'active' => $customer->isActive(),
            'created_at' => $customer->createdAt()->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function customerPortfolioItem(CustomerPortfolioItemDTO $item): array
    {
        $base = self::customer($item->customer);
        $base['portfolio'] = [
            'status' => $item->portfolioStatus,
            'balance' => self::bimonetary($item->balance),
            'credit_limit_usd' => $item->creditLimitUsd?->toDecimalString(),
            'credit_limit_usd_cents' => $item->creditLimitUsd?->amountCents,
            'available_credit_usd' => $item->availableCreditUsd?->toDecimalString(),
            'available_credit_usd_cents' => $item->availableCreditUsd?->amountCents,
            'active_credits_count' => $item->activeCreditsCount,
            'overdue_days' => $item->overdueDays,
            'next_due_date' => $item->nextDueDate?->format(DateTimeInterface::ATOM),
            'primary_credit_account_id' => $item->primaryCreditAccountId,
        ];

        return $base;
    }

    /**
     * @return array<string, mixed>
     */
    public static function customerCreditRecord(CustomerCreditRecordDTO $record, ExchangeRate $currentRate, DateTimeImmutable $now): array
    {
        $base = self::creditAccount($record->account, $currentRate, $now);
        $base['invoice_number'] = $record->invoiceNumber;
        $base['base_currency'] = 'USD';
        $base['sale_applied_rate'] = $record->saleAppliedRate?->toDecimalString();
        $base['overdue_days'] = $record->overdueDays;

        return $base;
    }

    /**
     * @return array<string, mixed>
     */
    public static function creditAccountListItem(CreditAccountListItemDTO $item, ExchangeRate $currentRate, DateTimeImmutable $now): array
    {
        $base = self::creditAccount($item->account, $currentRate, $now);
        $base['status'] = $item->effectiveStatus->value;
        $base['overdue_days'] = $item->overdueDays;
        $base['invoice_number'] = $item->invoiceNumber;
        $base['sale_applied_rate'] = $item->saleAppliedRate?->toDecimalString();
        $base['customer'] = $item->customer !== null ? [
            'id' => $item->customer->id()->value,
            'full_name' => $item->customer->fullName(),
            'document_id' => $item->customer->documentId(),
            'whatsapp_phone' => $item->customer->whatsappPhone()?->e164,
        ] : null;

        return $base;
    }

    /**
     * @return array<string, mixed>
     */
    public static function creditAccountSummary(CreditAccountSummaryDTO $summary): array
    {
        return [
            'total_count' => $summary->totalCount,
            'pending_count' => $summary->pendingCount,
            'paid_count' => $summary->paidCount,
            'overdue_count' => $summary->overdueCount,
            'pending_total' => self::bimonetary($summary->pendingTotal),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function creditAccount(CreditAccount $account, ExchangeRate $currentRate, DateTimeImmutable $now): array
    {
        return [
            'id' => $account->id()->value,
            'sale_id' => $account->saleId()->value,
            'customer_id' => $account->customerId()->value,
            'original_usd' => $account->originalAmountUsd()->toDecimalString(),
            'balance' => self::bimonetary($account->balanceAtRate($currentRate)),
            'due_date' => $account->dueDate()->format(DateTimeInterface::ATOM),
            'status' => $account->effectiveStatusAt($now)->value,
            'payments' => array_map(
                static fn(CreditPayment $p): array => [
                    'id' => $p->id->value,
                    'method' => $p->method->value,
                    'method_label' => $p->method->label(),
                    'currency' => $p->amountPaid->currency->value,
                    'amount_paid' => $p->amountPaid->toDecimalString(),
                    'applied_rate' => $p->appliedRate->toDecimalString(),
                    'applied_usd' => $p->appliedUsd->toDecimalString(),
                    'reference' => $p->reference,
                    'paid_at' => $p->paidAt->format(DateTimeInterface::ATOM),
                ],
                $account->payments(),
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function dailyMetrics(DailyMetrics $m): array
    {
        return [
            'date' => $m->date->format('Y-m-d'),
            'completed_sales_count' => $m->completedSalesCount,
            'voided_sales_count' => $m->voidedSalesCount,
            'gross_sales' => self::bimonetary($m->grossSales),
            'cost_of_goods_sold' => self::bimonetary($m->costOfGoodsSold),
            'net_profit' => self::bimonetary($m->netProfit),
            'credit_issued' => self::bimonetary($m->creditIssued),
            'credit_collected' => self::bimonetary($m->creditCollected),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function cashFlow(CashFlowSummary $cf): array
    {
        return [
            'from' => $cf->range->from->format(DateTimeInterface::ATOM),
            'to' => $cf->range->to->format(DateTimeInterface::ATOM),
            'total_inflow' => self::bimonetary($cf->totalInflow),
            'cash_sales_inflow' => $cf->cashSalesInflow !== null ? self::bimonetary($cf->cashSalesInflow) : null,
            'cash_sales_count' => $cf->cashSalesCount,
            'credit_collections_inflow' => $cf->creditCollectionsInflow !== null ? self::bimonetary($cf->creditCollectionsInflow) : null,
            'credit_collections_count' => $cf->creditCollectionsCount,
            'total_credit_pending' => self::bimonetary($cf->totalCreditPending),
            'by_payment_method' => array_map(
                static fn(PaymentMethodBreakdown $b): array => [
                    'method' => $b->method->value,
                    'method_label' => $b->method->label(),
                    'currency' => $b->totalNativeAmount->currency->value,
                    'total_native' => $b->totalNativeAmount->toDecimalString(),
                    'total_equivalent_usd' => $b->totalEquivalentUsd->toDecimalString(),
                    'transactions_count' => $b->transactionsCount,
                ],
                $cf->byPaymentMethod,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function inventoryValuation(InventoryValuation $v): array
    {
        return [
            'active_products_count' => $v->activeProductsCount,
            'total_units_in_stock' => $v->totalUnitsInStock,
            'low_stock_products_count' => $v->lowStockProductsCount,
            'invested_capital_cost' => self::bimonetary($v->investedCapitalCost),
            'projected_retail_value' => self::bimonetary($v->projectedRetailValue),
            'projected_net_profit' => self::bimonetary($v->projectedNetProfit),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function auditLog(AuditLog $log): array
    {
        return [
            'id' => $log->id->value,
            'tenant_id' => $log->tenantId?->value(),
            'actor_user_id' => $log->actorUserId->value,
            'action' => $log->action,
            'entity_type' => $log->entityType,
            'entity_id' => $log->entityId,
            'metadata' => $log->metadata,
            'occurred_at' => $log->occurredAt->format(DateTimeInterface::ATOM),
        ];
    }
}
