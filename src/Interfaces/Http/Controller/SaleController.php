<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http\Controller;

use DateTimeImmutable;
use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Application\Sales\DTO\RecordSaleInput;
use MultiPOS\Application\Sales\DTO\SaleHistoryFilter;
use MultiPOS\Application\Sales\DTO\SaleItemInput;
use MultiPOS\Application\Sales\DTO\SalePaymentInput;
use MultiPOS\Application\Sales\UseCase\GenerateSaleTicketUseCase;
use MultiPOS\Application\Sales\UseCase\GetPosCatalogUseCase;
use MultiPOS\Application\Sales\UseCase\GetSaleDetailUseCase;
use MultiPOS\Application\Sales\UseCase\ListSalesUseCase;
use MultiPOS\Application\Sales\UseCase\RecordSaleUseCase;
use MultiPOS\Application\Sales\UseCase\VoidSaleUseCase;
use MultiPOS\Domain\Sales\ValueObject\PaymentMethod;
use MultiPOS\Domain\Sales\ValueObject\TicketFormat;
use MultiPOS\Domain\Shared\Contract\ClockInterface;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Currency;
use MultiPOS\Domain\Shared\ValueObject\DateRange;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Interfaces\Http\JsonResponder;
use MultiPOS\Interfaces\Http\Request;
use MultiPOS\Interfaces\Http\Response;
use MultiPOS\Interfaces\Http\Validation\InputValidator;

final readonly class SaleController
{
    public function __construct(
        private GetPosCatalogUseCase $posCatalogUseCase,
        private RecordSaleUseCase $recordSaleUseCase,
        private VoidSaleUseCase $voidSaleUseCase,
        private ListSalesUseCase $listSalesUseCase,
        private GetSaleDetailUseCase $saleDetailUseCase,
        private GenerateSaleTicketUseCase $generateTicketUseCase,
        private GetEffectiveExchangeRateUseCase $getRateUseCase,
        private ClockInterface $clock,
    ) {}

    public function posCatalog(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $search = $request->queryParam('q');
        $snapshots = $this->posCatalogUseCase->execute($tenantId, $search);

        return JsonResponder::ok(array_map(
            static fn($s): array => JsonResponder::productSnapshot($s),
            $snapshots,
        ));
    }

    public function record(Request $request): Response
    {
        $context = $request->requireContext();
        $tenantId = $context->requireTenantId();

        $rawItems = InputValidator::requireListOfObjects($request->body, 'items');
        $rawPayments = InputValidator::requireListOfObjects($request->body, 'payments');

        $items = [];

        foreach ($rawItems as $rawItem) {
            $items[] = new SaleItemInput(
                tenantProductId: Uuid::fromString(InputValidator::requireString($rawItem, 'tenant_product_id')),
                quantity: InputValidator::requireInt($rawItem, 'quantity'),
            );
        }

        if ($items === []) {
            throw new InvalidValueException('La venta requiere al menos un producto.');
        }

        $payments = [];

        foreach ($rawPayments as $rawPay) {
            $methodRaw = InputValidator::requireString($rawPay, 'method');
            $method = PaymentMethod::tryFrom($methodRaw);

            if ($method === null) {
                throw new InvalidValueException(sprintf('Metodo de pago invalido: "%s".', $methodRaw));
            }

            $currencyRaw = InputValidator::optionalString($rawPay, 'currency') ?? $method->defaultCurrency()->value;
            $currency = Currency::tryFrom($currencyRaw);

            if ($currency === null) {
                throw new InvalidValueException(sprintf('Moneda invalida: "%s".', $currencyRaw));
            }

            $payments[] = new SalePaymentInput(
                method: $method,
                amount: Money::fromDecimalString(InputValidator::requireString($rawPay, 'amount'), $currency),
                reference: InputValidator::optionalString($rawPay, 'reference'),
            );
        }

        if ($payments === []) {
            throw new InvalidValueException('La venta requiere al menos un metodo de pago.');
        }

        $customerIdRaw = InputValidator::optionalString($request->body, 'customer_id');
        $dueDateRaw = InputValidator::optionalString($request->body, 'credit_due_date');

        $input = new RecordSaleInput(
            items: $items,
            payments: $payments,
            customerId: $customerIdRaw !== null ? Uuid::fromString($customerIdRaw) : null,
            creditDueDate: $dueDateRaw !== null ? new DateTimeImmutable($dueDateRaw) : null,
        );

        $result = $this->recordSaleUseCase->execute($tenantId, $context->userId(), $input);
        $rate = $this->getRateUseCase->execute($tenantId)->rate;

        return JsonResponder::ok([
            'sale' => JsonResponder::sale($result->sale),
            'credit_account' => $result->creditAccount !== null
                ? JsonResponder::creditAccount($result->creditAccount, $rate, $this->clock->now())
                : null,
        ], 201);
    }

    public function list(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $fromRaw = $request->queryParam('from');
        $toRaw = $request->queryParam('to');

        $range = null;

        if (($fromRaw !== null && trim($fromRaw) !== '') || ($toRaw !== null && trim($toRaw) !== '')) {
            $fromDate = $fromRaw !== null && trim($fromRaw) !== ''
                ? $this->parseDateBound($fromRaw, false)
                : new DateTimeImmutable('1970-01-01 00:00:00');
            $toDate = $toRaw !== null && trim($toRaw) !== ''
                ? $this->parseDateBound($toRaw, true)
                : new DateTimeImmutable('2099-12-31 23:59:59');
            $range = new DateRange($fromDate, $toDate);
        }

        $methodRaw = $request->queryParam('payment_method');
        $paymentMethod = null;

        if ($methodRaw !== null && trim($methodRaw) !== '') {
            $paymentMethod = PaymentMethod::tryFrom(strtoupper(trim($methodRaw)));

            if ($paymentMethod === null) {
                throw new InvalidValueException(sprintf('Metodo de pago invalido para filtro: "%s".', $methodRaw));
            }
        }

        $minRaw = $request->queryParam('min_usd');
        $maxRaw = $request->queryParam('max_usd');

        $filter = new SaleHistoryFilter(
            search: $request->queryParam('q'),
            range: $range,
            status: strtolower($request->queryParam('status') ?? 'all'),
            paymentMethod: $paymentMethod,
            minUsd: $minRaw !== null && trim($minRaw) !== '' ? Money::fromDecimalString($minRaw, Currency::USD) : null,
            maxUsd: $maxRaw !== null && trim($maxRaw) !== '' ? Money::fromDecimalString($maxRaw, Currency::USD) : null,
            page: max(1, (int) ($request->queryParam('page') ?? '1')),
            perPage: max(1, min(100, (int) ($request->queryParam('per_page') ?? '15'))),
        );

        $result = $this->listSalesUseCase->execute($tenantId, $filter);

        return JsonResponder::ok(
            data: array_map(
                static fn($item): array => JsonResponder::saleHistoryItem($item),
                $result->items,
            ),
            statusCode: 200,
            meta: [
                'page' => $result->page,
                'per_page' => $result->perPage,
                'total' => $result->total,
                'total_pages' => $result->totalPages,
                'summary' => JsonResponder::saleHistorySummary($result->summary),
            ],
        );
    }

    public function show(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $saleId = Uuid::fromString($request->routeParam('id'));
        $item = $this->saleDetailUseCase->execute($tenantId, $saleId);

        return JsonResponder::ok(JsonResponder::saleHistoryItem($item));
    }

    public function void(Request $request): Response
    {
        $context = $request->requireContext();
        $tenantId = $context->requireTenantId();
        $saleId = Uuid::fromString($request->routeParam('id'));
        $reason = InputValidator::optionalString($request->body, 'reason');

        $sale = $this->voidSaleUseCase->execute($tenantId, $saleId, $context->userId(), $reason);

        return JsonResponder::ok(JsonResponder::sale($sale));
    }

    public function ticket(Request $request): Response
    {
        $tenantId = $request->requireContext()->requireTenantId();
        $saleId = Uuid::fromString($request->routeParam('id'));
        $formatRaw = strtolower($request->queryParam('format') ?? 'html');
        $format = TicketFormat::tryFrom($formatRaw);

        if ($format === null) {
            throw new InvalidValueException(sprintf('Formato de ticket no soportado: "%s". Use html o text.', $formatRaw));
        }

        $rendered = $this->generateTicketUseCase->execute($tenantId, $saleId, $format);

        return Response::raw(
            body: $rendered->content,
            contentType: $rendered->contentType,
            statusCode: 200,
            extraHeaders: ['Content-Disposition' => sprintf('inline; filename="%s"', $rendered->filename)],
        );
    }

    private function parseDateBound(string $raw, bool $endOfDay): DateTimeImmutable
    {
        $trimmed = trim($raw);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1) {
            return new DateTimeImmutable($trimmed . ($endOfDay ? ' 23:59:59' : ' 00:00:00'));
        }

        return new DateTimeImmutable($trimmed);
    }
}
