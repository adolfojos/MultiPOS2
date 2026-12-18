<?php

declare(strict_types=1);

namespace MultiPOS\Application\Receivables\UseCase;

use DateTimeImmutable;
use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Application\Receivables\DTO\CustomerPortfolioItemDTO;
use MultiPOS\Application\Receivables\DTO\PaginatedCustomersDTO;
use MultiPOS\Domain\Receivables\Contract\CreditAccountRepositoryInterface;
use MultiPOS\Domain\Receivables\Contract\CustomerRepositoryInterface;
use MultiPOS\Domain\Receivables\Entity\CreditAccount;
use MultiPOS\Domain\Receivables\Entity\Customer;
use MultiPOS\Domain\Receivables\ValueObject\CreditStatus;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\ValueObject\BimonetaryAmount;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\TenantId;

final readonly class ListCustomersUseCase
{
    public function __construct(
        private CustomerRepositoryInterface $customerRepository,
        private CreditAccountRepositoryInterface $creditRepository,
        private GetEffectiveExchangeRateUseCase $getRateUseCase,
        private ClockInterface $clock,
    ) {}

    public function execute(
        TenantId $tenantId,
        ?string $search = null,
        string $filter = 'all',
        int $page = 1,
        int $perPage = 15,
    ): PaginatedCustomersDTO {
        $safePage = max(1, $page);
        $safePerPage = max(1, min(100, $perPage));
        $now = $this->clock->now();
        $rate = $this->getRateUseCase->execute($tenantId)->rate;

        $customers = $this->customerRepository->findAllByTenant($tenantId, $search, 2000, 0, false);
        $accounts = $this->creditRepository->findByTenant($tenantId, null, null, 5000, 0);

        /** @var array<string, list<CreditAccount>> $accountsByCustomer */
        $accountsByCustomer = [];

        foreach ($accounts as $account) {
            $accountsByCustomer[$account->customerId()->value][] = $account;
        }

        $enriched = [];

        foreach ($customers as $customer) {
            $custAccounts = $accountsByCustomer[$customer->id()->value] ?? [];
            $summary = self::buildSummary($customer, $custAccounts, $rate, $now);

            $matches = match ($filter) {
                'with_debt' => $summary->balance->usd->isPositive(),
                'overdue' => $summary->portfolioStatus === 'OVERDUE',
                'up_to_date' => $summary->balance->usd->isZero(),
                'with_whatsapp' => $customer->hasWhatsApp(),
                default => true,
            };

            if ($matches) {
                $enriched[] = $summary;
            }
        }

        $total = count($enriched);
        $totalPages = max(1, (int) ceil($total / $safePerPage));
        $offset = ($safePage - 1) * $safePerPage;
        $pagedItems = array_slice($enriched, $offset, $safePerPage);

        return new PaginatedCustomersDTO(
            items: $pagedItems,
            page: $safePage,
            perPage: $safePerPage,
            total: $total,
            totalPages: $totalPages,
        );
    }

    /**
     * @param list<CreditAccount> $accounts
     */
    public static function buildSummary(
        Customer $customer,
        array $accounts,
        ExchangeRate $rate,
        DateTimeImmutable $now,
    ): CustomerPortfolioItemDTO {
        $totalBalanceUsd = Money::zero(Currency::USD);
        $activeCount = 0;
        $maxOverdueDays = 0;
        $nextDueDate = null;
        $primaryCreditId = null;

        foreach ($accounts as $account) {
            if ($account->balanceUsd()->isZero()) {
                continue;
            }

            ++$activeCount;
            $totalBalanceUsd = $totalBalanceUsd->add($account->balanceUsd());

            if ($primaryCreditId === null) {
                $primaryCreditId = $account->id()->value;
            }

            if ($nextDueDate === null || $account->dueDate() < $nextDueDate) {
                $nextDueDate = $account->dueDate();
                $primaryCreditId = $account->id()->value;
            }

            if ($account->effectiveStatusAt($now) === CreditStatus::OVERDUE) {
                $days = (int) $account->dueDate()->diff($now)->days;

                if ($days > $maxOverdueDays) {
                    $maxOverdueDays = $days;
                }
            }
        }

        $portfolioStatus = 'UP_TO_DATE';

        if ($maxOverdueDays > 0) {
            $portfolioStatus = 'OVERDUE';
        } elseif ($totalBalanceUsd->isPositive()) {
            $portfolioStatus = 'PENDING';
        }

        $creditLimit = $customer->creditLimitUsd();
        $availableCredit = null;

        if ($creditLimit !== null) {
            $diffCents = max(0, $creditLimit->amountCents - $totalBalanceUsd->amountCents);
            $availableCredit = Money::usd($diffCents);
        }

        return new CustomerPortfolioItemDTO(
            customer: $customer,
            portfolioStatus: $portfolioStatus,
            balance: BimonetaryAmount::fromUsd($totalBalanceUsd, $rate),
            creditLimitUsd: $creditLimit,
            availableCreditUsd: $availableCredit,
            activeCreditsCount: $activeCount,
            overdueDays: $maxOverdueDays,
            nextDueDate: $nextDueDate,
            primaryCreditAccountId: $primaryCreditId,
        );
    }
}
