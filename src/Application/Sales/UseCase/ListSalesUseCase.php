<?php

declare(strict_types=1);

namespace MultiPOS\Application\Sales\UseCase;

use DateTimeImmutable;
use MultiPOS\Application\Sales\DTO\PaginatedSalesHistoryDTO;
use MultiPOS\Application\Sales\DTO\SaleHistoryFilter;
use MultiPOS\Application\Sales\DTO\SaleHistoryItemDTO;
use MultiPOS\Application\Sales\DTO\SaleHistorySummaryDTO;
use MultiPOS\Domain\Receivables\Contract\CreditAccountRepositoryInterface;
use MultiPOS\Domain\Receivables\Contract\CustomerRepositoryInterface;
use MultiPOS\Domain\Receivables\Entity\CreditAccount;
use MultiPOS\Domain\Receivables\Entity\Customer;
use MultiPOS\Domain\Sales\Contract\SaleRepositoryInterface;
use MultiPOS\Domain\Sales\Entity\Sale;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\TenantId;

final readonly class ListSalesUseCase
{
    public function __construct(
        private SaleRepositoryInterface $saleRepository,
        private CustomerRepositoryInterface $customerRepository,
        private CreditAccountRepositoryInterface $creditRepository,
        private ClockInterface $clock,
    ) {}

    public function execute(TenantId $tenantId, ?SaleHistoryFilter $filter = null): PaginatedSalesHistoryDTO
    {
        $f = $filter ?? new SaleHistoryFilter();
        $safePage = max(1, $f->page);
        $safePerPage = max(1, min(100, $f->perPage));
        $now = $this->clock->now();

        $allSales = $this->saleRepository->findByTenant($tenantId, $f->range, 5000, 0);
        $customers = $this->customerRepository->findAllByTenant($tenantId, null, 5000, 0, true);
        $credits = $this->creditRepository->findByTenant($tenantId, null, null, 5000, 0);

        /** @var array<string, Customer> $customerMap */
        $customerMap = [];

        foreach ($customers as $c) {
            $customerMap[$c->id()->value] = $c;
        }

        /** @var array<string, CreditAccount> $creditBySale */
        $creditBySale = [];

        foreach ($credits as $acc) {
            $creditBySale[$acc->saleId()->value] = $acc;
        }

        $query = $f->search !== null && trim($f->search) !== '' ? mb_strtolower(trim($f->search)) : null;

        $matched = [];
        $completedCount = 0;
        $voidedCount = 0;
        $creditCount = 0;
        $cashCount = 0;
        $completedTotalUsd = Money::zero(Currency::USD);
        $completedTotalVes = Money::zero(Currency::VES);
        $voidedTotalUsd = Money::zero(Currency::USD);
        $voidedTotalVes = Money::zero(Currency::VES);
        $creditTotalUsd = Money::zero(Currency::USD);

        foreach ($allSales as $sale) {
            $customer = $sale->customerId() !== null ? ($customerMap[$sale->customerId()->value] ?? null) : null;
            $creditAccount = $creditBySale[$sale->id()->value] ?? null;
            $item = self::buildItem($sale, $customer, $creditAccount, $now);

            if (!$this->matchesFilter($item, $f, $query)) {
                continue;
            }

            $matched[] = $item;

            if ($sale->isVoided()) {
                ++$voidedCount;
                $voidedTotalUsd = $voidedTotalUsd->add($sale->totalUsd());
                $voidedTotalVes = $voidedTotalVes->add($sale->totalVes());
            } else {
                ++$completedCount;
                $completedTotalUsd = $completedTotalUsd->add($sale->totalUsd());
                $completedTotalVes = $completedTotalVes->add($sale->totalVes());

                if ($item->saleCondition === 'CREDIT') {
                    ++$creditCount;
                    $creditTotalUsd = $creditTotalUsd->add($sale->creditUsd());
                } else {
                    ++$cashCount;
                }
            }
        }

        $total = count($matched);
        $totalPages = max(1, (int) ceil($total / $safePerPage));
        $offset = ($safePage - 1) * $safePerPage;
        $pagedItems = array_slice($matched, $offset, $safePerPage);

        return new PaginatedSalesHistoryDTO(
            items: $pagedItems,
            summary: new SaleHistorySummaryDTO(
                totalCount: $total,
                completedCount: $completedCount,
                voidedCount: $voidedCount,
                creditCount: $creditCount,
                cashCount: $cashCount,
                completedTotalUsd: $completedTotalUsd,
                completedTotalVes: $completedTotalVes,
                voidedTotalUsd: $voidedTotalUsd,
                voidedTotalVes: $voidedTotalVes,
                creditTotalUsd: $creditTotalUsd,
            ),
            page: $safePage,
            perPage: $safePerPage,
            total: $total,
            totalPages: $totalPages,
        );
    }

    public static function buildItem(
        Sale $sale,
        ?Customer $customer,
        ?CreditAccount $creditAccount,
        DateTimeImmutable $now,
    ): SaleHistoryItemDTO {
        $isCredit = $sale->creditUsd()->isPositive();
        $condition = $isCredit ? 'CREDIT' : 'CASH';

        $labels = [];

        foreach ($sale->payments() as $p) {
            $labels[$p->method->value] = $p->method->label();
        }

        $labelList = array_values($labels);
        $paymentSummary = count($labelList) > 1
            ? 'Mixto (' . implode(' + ', $labelList) . ')'
            : $labelList[0];

        return new SaleHistoryItemDTO(
            sale: $sale,
            customer: $customer,
            saleCondition: $condition,
            paymentSummary: $paymentSummary,
            creditAccount: $creditAccount,
            creditStatus: $creditAccount?->effectiveStatusAt($now),
            creditBalanceUsd: $creditAccount?->balanceUsd(),
        );
    }

    private function matchesFilter(SaleHistoryItemDTO $item, SaleHistoryFilter $f, ?string $query): bool
    {
        $sale = $item->sale;

        $statusMatch = match (strtolower($f->status)) {
            'completed' => !$sale->isVoided(),
            'voided' => $sale->isVoided(),
            'credit' => $item->saleCondition === 'CREDIT',
            'cash' => $item->saleCondition === 'CASH',
            default => true,
        };

        if (!$statusMatch) {
            return false;
        }

        if ($f->paymentMethod !== null) {
            $hasMethod = false;

            foreach ($sale->payments() as $p) {
                if ($p->method === $f->paymentMethod) {
                    $hasMethod = true;
                    break;
                }
            }

            if (!$hasMethod) {
                return false;
            }
        }

        if ($f->minUsd !== null && $sale->totalUsd()->isLessThan($f->minUsd)) {
            return false;
        }

        if ($f->maxUsd !== null && $sale->totalUsd()->isGreaterThan($f->maxUsd)) {
            return false;
        }

        if ($query !== null) {
            $haystackParts = [
                $sale->invoiceNumber(),
                $item->customer?->fullName() ?? 'consumidor final',
                $item->customer?->documentId() ?? '',
                $item->paymentSummary,
            ];

            foreach ($sale->payments() as $p) {
                if ($p->reference !== null) {
                    $haystackParts[] = $p->reference;
                }
            }

            $haystack = mb_strtolower(implode(' ', $haystackParts));

            if (!str_contains($haystack, $query)) {
                return false;
            }
        }

        return true;
    }
}
