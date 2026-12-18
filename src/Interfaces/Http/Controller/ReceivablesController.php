<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http\Controller;

use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Application\Receivables\DTO\RecordCreditPaymentInput;
use MultiPOS\Application\Receivables\DTO\SaveCustomerInput;
use MultiPOS\Application\Receivables\UseCase\DeactivateCustomerUseCase;
use MultiPOS\Application\Receivables\UseCase\GenerateCustomerWhatsAppStatementUseCase;
use MultiPOS\Application\Receivables\UseCase\GenerateWhatsAppReminderUseCase;
use MultiPOS\Application\Receivables\UseCase\GetCustomerDetailUseCase;
use MultiPOS\Application\Receivables\UseCase\ListCreditAccountsUseCase;
use MultiPOS\Application\Receivables\UseCase\ListCustomersUseCase;
use MultiPOS\Application\Receivables\UseCase\RecordCreditPaymentUseCase;
use MultiPOS\Application\Receivables\UseCase\SaveCustomerUseCase;
use MultiPOS\Domain\Sales\ValueObject\PaymentMethod;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\DocumentId;
use MultiPOS\Domain\Shared\ValueObject\Email;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\PhoneNumber;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Interfaces\Http\JsonResponder;
use MultiPOS\Interfaces\Http\Request;
use MultiPOS\Interfaces\Http\Response;
use MultiPOS\Interfaces\Http\Validation\InputValidator;

final readonly class ReceivablesController
{
    public function __construct(
        private SaveCustomerUseCase $saveCustomerUseCase,
        private ListCustomersUseCase $listCustomersUseCase,
        private GetCustomerDetailUseCase $customerDetailUseCase,
        private DeactivateCustomerUseCase $deactivateCustomerUseCase,
        private GenerateCustomerWhatsAppStatementUseCase $customerWhatsAppStatementUseCase,
        private ListCreditAccountsUseCase $listCreditsUseCase,
        private RecordCreditPaymentUseCase $recordPaymentUseCase,
        private GenerateWhatsAppReminderUseCase $whatsAppReminderUseCase,
        private GetEffectiveExchangeRateUseCase $getRateUseCase,
        private ClockInterface $clock,
    ) {}

    public function listCustomers(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $search = $request->queryParam('q');
        $filter = strtolower($request->queryParam('filter') ?? 'all');
        $page = max(1, (int) ($request->queryParam('page') ?? '1'));
        $perPage = max(1, min(100, (int) ($request->queryParam('per_page') ?? '15')));

        $result = $this->listCustomersUseCase->execute($tenantId, $search, $filter, $page, $perPage);

        return JsonResponder::ok(
            data: array_map(
                static fn($item): array => JsonResponder::customerPortfolioItem($item),
                $result->items,
            ),
            statusCode: 200,
            meta: [
                'page' => $result->page,
                'per_page' => $result->perPage,
                'total' => $result->total,
                'total_pages' => $result->totalPages,
            ],
        );
    }

    public function showCustomer(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $customerId = Uuid::fromString($request->routeParam('id'));
        $detail = $this->customerDetailUseCase->execute($tenantId, $customerId);
        $now = $this->clock->now();

        return JsonResponder::ok([
            'customer' => JsonResponder::customerPortfolioItem($detail->summary),
            'currency_policy' => [
                'debt_base_currency' => 'USD',
                'current_rate' => $detail->currentRate->toDecimalString(),
                'description' => 'La deuda se pacta anclada en USD; los abonos en bolívares (VES) se acreditan usando la tasa BCV/referencia vigente del día del pago.',
            ],
            'credits' => array_map(
                static fn($rec): array => JsonResponder::customerCreditRecord($rec, $detail->currentRate, $now),
                $detail->credits,
            ),
        ]);
    }

    public function createCustomer(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $customer = $this->saveCustomerUseCase->execute($tenantId, $this->buildCustomerInput($request));
        $rate = $this->getRateUseCase->execute($tenantId)->rate;
        $summary = ListCustomersUseCase::buildSummary($customer, [], $rate, $this->clock->now());

        return JsonResponder::ok(JsonResponder::customerPortfolioItem($summary), 201);
    }

    public function updateCustomer(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $customerId = Uuid::fromString($request->routeParam('id'));
        $customer = $this->saveCustomerUseCase->execute($tenantId, $this->buildCustomerInput($request), $customerId);

        return JsonResponder::ok(JsonResponder::customer($customer));
    }

    public function deactivateCustomer(Request $request): Response
    {
        $context = $request->requireContext();
        $tenantId = $context->requireTenantId();
        $customerId = Uuid::fromString($request->routeParam('id'));

        $this->deactivateCustomerUseCase->execute($tenantId, $customerId, $context->userId());

        return JsonResponder::ok(['deactivated' => true, 'id' => $customerId->value]);
    }

    public function customerWhatsAppStatement(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $customerId = Uuid::fromString($request->routeParam('id'));

        $payload = $this->customerWhatsAppStatementUseCase->execute($tenantId, $customerId);

        return JsonResponder::ok([
            'phone_number' => $payload->phoneNumber->e164,
            'whatsapp_digits' => $payload->phoneNumber->toWhatsAppDigits(),
            'message' => $payload->message,
            'deep_link_url' => $payload->deepLinkUrl,
        ]);
    }

    public function listCredits(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $statusRaw = $request->queryParam('status');
        $customerIdRaw = $request->queryParam('customer_id');
        $customerId = $customerIdRaw !== null && $customerIdRaw !== '' ? Uuid::fromString($customerIdRaw) : null;
        $search = $request->queryParam('q');

        $result = $this->listCreditsUseCase->execute(
            tenantId: $tenantId,
            statusFilter: $statusRaw,
            customerId: $customerId,
            search: $search,
        );
        $now = $this->clock->now();

        return JsonResponder::ok(
            data: array_map(
                static fn($item): array => JsonResponder::creditAccountListItem($item, $result->currentRate, $now),
                $result->items,
            ),
            statusCode: 200,
            meta: [
                'summary' => JsonResponder::creditAccountSummary($result->summary),
                'current_rate' => $result->currentRate->toDecimalString(),
            ],
        );
    }

    public function recordCreditPayment(Request $request): Response
    {
        $context = $request->requireContext();
        $tenantId = $context->requireTenantId();
        $creditId = Uuid::fromString($request->routeParam('id'));

        $methodRaw = InputValidator::requireString($request->body, 'method');
        $method = PaymentMethod::tryFrom($methodRaw);

        if ($method === null) {
            throw new InvalidValueException(sprintf('Metodo de pago invalido: "%s".', $methodRaw));
        }

        $currencyRaw = InputValidator::optionalString($request->body, 'currency') ?? $method->defaultCurrency()->value;
        $currency = Currency::tryFrom($currencyRaw);

        if ($currency === null) {
            throw new InvalidValueException(sprintf('Moneda invalida: "%s".', $currencyRaw));
        }

        $account = $this->recordPaymentUseCase->execute(
            tenantId: $tenantId,
            creditAccountId: $creditId,
            actorUserId: $context->userId(),
            input: new RecordCreditPaymentInput(
                method: $method,
                amountPaid: Money::fromDecimalString(InputValidator::requireString($request->body, 'amount'), $currency),
                reference: InputValidator::optionalString($request->body, 'reference'),
            ),
        );

        $rate = $this->getRateUseCase->execute($tenantId)->rate;

        return JsonResponder::ok(JsonResponder::creditAccount($account, $rate, $this->clock->now()), 201);
    }

    public function whatsAppReminder(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $creditId = Uuid::fromString($request->routeParam('id'));

        $payload = $this->whatsAppReminderUseCase->execute($tenantId, $creditId);

        return JsonResponder::ok([
            'phone_number' => $payload->phoneNumber->e164,
            'whatsapp_digits' => $payload->phoneNumber->toWhatsAppDigits(),
            'message' => $payload->message,
            'deep_link_url' => $payload->deepLinkUrl,
        ]);
    }

    private function buildCustomerInput(Request $request): SaveCustomerInput
    {
        $emailRaw = InputValidator::optionalString($request->body, 'email');
        $phoneRaw = InputValidator::optionalString($request->body, 'whatsapp_phone');
        $limitRaw = InputValidator::optionalString($request->body, 'credit_limit_usd');

        return new SaveCustomerInput(
            fullName: InputValidator::requireString($request->body, 'full_name'),
            documentId: DocumentId::fromString(InputValidator::requireString($request->body, 'document_id')),
            whatsappPhone: $phoneRaw !== null ? PhoneNumber::fromString($phoneRaw) : null,
            email: $emailRaw !== null ? Email::fromString($emailRaw) : null,
            creditLimitUsd: $limitRaw !== null ? Money::fromDecimalString($limitRaw, Currency::USD) : null,
        );
    }
}
