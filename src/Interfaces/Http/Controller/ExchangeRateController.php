<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http\Controller;

use DateTimeInterface;
use MultiPOS\Application\ExchangeRate\UseCase\GetEffectiveExchangeRateUseCase;
use MultiPOS\Application\ExchangeRate\UseCase\SetGlobalBcvRateUseCase;
use MultiPOS\Application\ExchangeRate\UseCase\SetManualExchangeRateUseCase;
use MultiPOS\Application\ExchangeRate\UseCase\SyncBcvRateUseCase;
use MultiPOS\Domain\ExchangeRate\Contract\ExchangeRateRepositoryInterface;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;
use MultiPOS\Interfaces\Http\JsonResponder;
use MultiPOS\Interfaces\Http\Request;
use MultiPOS\Interfaces\Http\Response;
use MultiPOS\Interfaces\Http\Validation\InputValidator;

final readonly class ExchangeRateController
{
    public function __construct(
        private GetEffectiveExchangeRateUseCase $getEffectiveUseCase,
        private SyncBcvRateUseCase $syncBcvUseCase,
        private SetManualExchangeRateUseCase $setManualUseCase,
        private SetGlobalBcvRateUseCase $setGlobalBcvUseCase,
        private ExchangeRateRepositoryInterface $rateRepository,
    ) {}

    public function current(Request $request): Response
    {
        $context = $request->requireContext();
        $effective = $this->getEffectiveUseCase->execute($context->tenantId());

        return JsonResponder::ok([
            'rate' => $effective->rate->toDecimalString(),
            'rate_scaled' => $effective->rate->rateScaled,
            'source' => $effective->source->value,
            'is_tenant_manual_override' => $effective->isTenantManualOverride,
            'effective_at' => $effective->effectiveAt->format(DateTimeInterface::ATOM),
        ]);
    }

    public function syncBcv(Request $request): Response
    {
        $context = $request->requireContext();
        $record = $this->syncBcvUseCase->execute($context->userId());

        return JsonResponder::ok([
            'id' => $record->id->value,
            'rate' => $record->rate->toDecimalString(),
            'source' => $record->source->value,
            'effective_at' => $record->effectiveAt->format(DateTimeInterface::ATOM),
        ], 201);
    }

    public function setGlobalManual(Request $request): Response
    {
        $context = $request->requireContext();
        $rate = ExchangeRate::fromDecimalString(InputValidator::requireString($request->body, 'rate'));
        $notes = InputValidator::optionalString($request->body, 'notes');

        $record = $this->setGlobalBcvUseCase->execute($context->userId(), $rate, $notes);

        return JsonResponder::ok([
            'id' => $record->id->value,
            'rate' => $record->rate->toDecimalString(),
            'source' => $record->source->value,
            'effective_at' => $record->effectiveAt->format(DateTimeInterface::ATOM),
            'notes' => $record->notes,
        ], 201);
    }

    public function setManual(Request $request): Response
    {
        $context = $request->requireContext();
        $tenantId = $context->requireTenantId();

        $enableManual = InputValidator::optionalBool($request->body, 'enable_manual', true) ?? true;
        $rateRaw = InputValidator::optionalString($request->body, 'rate');
        $rate = $rateRaw !== null ? ExchangeRate::fromDecimalString($rateRaw) : null;
        $notes = InputValidator::optionalString($request->body, 'notes');

        $record = $this->setManualUseCase->execute(
            tenantId: $tenantId,
            actorUserId: $context->userId(),
            enableManualMode: $enableManual,
            manualRate: $rate,
            notes: $notes,
        );

        return JsonResponder::ok([
            'manual_mode_enabled' => $enableManual,
            'record' => $record !== null ? [
                'id' => $record->id->value,
                'rate' => $record->rate->toDecimalString(),
                'source' => $record->source->value,
                'effective_at' => $record->effectiveAt->format(DateTimeInterface::ATOM),
            ] : null,
        ]);
    }

    public function history(Request $request): Response
    {
        $context = $request->requireContext();
        $records = $this->rateRepository->findHistory($context->tenantId(), 30);

        return JsonResponder::ok(array_map(
            static fn($r): array => [
                'id' => $r->id->value,
                'rate' => $r->rate->toDecimalString(),
                'source' => $r->source->value,
                'effective_at' => $r->effectiveAt->format(DateTimeInterface::ATOM),
                'notes' => $r->notes,
            ],
            $records,
        ));
    }
}
