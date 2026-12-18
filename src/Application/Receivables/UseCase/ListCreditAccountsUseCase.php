<?php

declare(strict_types=1);

namespace MultiPOS\Application\Receivables\UseCase;

use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Application\Receivables\DTO\CreditAccountListItemDTO;
use MultiPOS\Application\Receivables\DTO\CreditAccountListResultDTO;
use MultiPOS\Application\Receivables\DTO\CreditAccountSummaryDTO;
use MultiPOS\Domain\Receivables\Contract\CreditAccountRepositoryInterface;
use MultiPOS\Domain\Receivables\Contract\CustomerRepositoryInterface;
use MultiPOS\Domain\Receivables\ValueObject\CreditStatus;
use MultiPOS\Domain\Sales\Contract\SaleRepositoryInterface;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\ValueObject\BimonetaryAmount;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;

final readonly class ListCreditAccountsUseCase
{
    public function __construct(
        private CreditAccountRepositoryInterface $creditRepository,
        private CustomerRepositoryInterface $customerRepository,
        private SaleRepositoryInterface $saleRepository,
        private GetEffectiveExchangeRateUseCase $getRateUseCase,
        private ClockInterface $clock,
    ) {}

    public function execute(
        TenantId $tenantId,
        ?string $statusFilter = null,
        ?Uuid $customerId = null,
        ?string $search = null,
        int $limit = 200,
        int $offset = 0,
    ): CreditAccountListResultDTO {
        // Traer todas las cuentas del tenant (o del cliente) y evaluar estado efectivo real (incl. OVERDUE)
        $allAccounts = $this->creditRepository->findByTenant($tenantId, null, $customerId, 2000, 0);
        $now = $this->clock->now();
        $rate = $this->getRateUseCase->execute($tenantId)->rate;

        $totalCount = 0;
        $pendingCount = 0;
        $paidCount = 0;
        $overdueCount = 0;
        $pendingUsdCents = 0;

        $query = $search !== null && trim($search) !== '' ? mb_strtolower(trim($search)) : null;
        $statusNorm = strtolower(trim($statusFilter ?? 'all'));

        $matched = [];

        foreach ($allAccounts as $account) {
            $effectiveStatus = $account->effectiveStatusAt($now);
            $overdueDays = $effectiveStatus === CreditStatus::OVERDUE
                ? max(1, (int) $account->dueDate()->diff($now)->days)
                : 0;

            ++$totalCount;

            if ($effectiveStatus === CreditStatus::PAID) {
                ++$paidCount;
            } else {
                ++$pendingCount;
                $pendingUsdCents += $account->balanceUsd()->amountCents;

                if ($effectiveStatus === CreditStatus::OVERDUE) {
                    ++$overdueCount;
                }
            }

            $statusMatches = match ($statusNorm) {
                '', 'all' => true,
                'pending', 'open' => $effectiveStatus !== CreditStatus::PAID,
                'partial' => $effectiveStatus === CreditStatus::PARTIAL,
                'paid' => $effectiveStatus === CreditStatus::PAID,
                'overdue' => $effectiveStatus === CreditStatus::OVERDUE,
                default => strtolower($effectiveStatus->value) === $statusNorm,
            };

            if (!$statusMatches) {
                continue;
            }

            $customer = $this->customerRepository->findById($tenantId, $account->customerId());
            $sale = $this->saleRepository->findById($tenantId, $account->saleId());
            $invoiceNumber = $sale?->invoiceNumber();

            if ($query !== null) {
                $haystack = mb_strtolower(implode(' ', array_filter([
                    $customer?->fullName(),
                    $customer?->documentId(),
                    $customer?->whatsappPhone()?->e164,
                    $invoiceNumber,
                ])));

                if (!str_contains($haystack, $query)) {
                    continue;
                }
            }

            $matched[] = new CreditAccountListItemDTO(
                account: $account,
                customer: $customer,
                invoiceNumber: $invoiceNumber,
                saleAppliedRate: $sale?->appliedRate(),
                effectiveStatus: $effectiveStatus,
                overdueDays: $overdueDays,
                balance: $account->balanceAtRate($rate),
            );
        }

        $safeLimit = max(1, min(200, $limit));
        $safeOffset = max(0, $offset);
        $paged = array_slice($matched, $safeOffset, $safeLimit);

        return new CreditAccountListResultDTO(
            items: $paged,
            summary: new CreditAccountSummaryDTO(
                totalCount: $totalCount,
                pendingCount: $pendingCount,
                paidCount: $paidCount,
                overdueCount: $overdueCount,
                pendingTotal: BimonetaryAmount::fromUsd(new Money($pendingUsdCents, Currency::USD), $rate),
            ),
            currentRate: $rate,
        );
    }
}
