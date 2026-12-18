<?php

declare(strict_types=1);

namespace MultiPOS\Application\ExchangeRate\UseCase;

use MultiPOS\Application\ExchangeRate\DTO\EffectiveRateDTO;
use MultiPOS\Domain\ExchangeRate\Contract\ExchangeRateRepositoryInterface;
use MultiPOS\Domain\ExchangeRate\ValueObject\RateSource;
use MultiPOS\Domain\Shared\Exception\DomainException;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;

final readonly class GetEffectiveExchangeRateUseCase
{
    public function __construct(
        private ExchangeRateRepositoryInterface $rateRepository,
        private TenantRepositoryInterface $tenantRepository,
    ) {}

    public function execute(?TenantId $tenantId): EffectiveRateDTO
    {
        if ($tenantId !== null) {
            $tenant = $this->tenantRepository->findById($tenantId);

            if ($tenant !== null && $tenant->usesManualExchangeRate()) {
                $manual = $this->rateRepository->findLatestManualForTenant($tenantId);

                if ($manual !== null) {
                    return new EffectiveRateDTO(
                        rate: $manual->rate,
                        source: RateSource::MANUAL_OVERRIDE,
                        effectiveAt: $manual->effectiveAt,
                        isTenantManualOverride: true,
                    );
                }
            }
        }

        $bcv = $this->rateRepository->findLatestGlobalBcv();

        if ($bcv === null) {
            throw new DomainException(
                'No existe ninguna tasa BCV registrada en el sistema. Sincronice la tasa oficial primero.',
                'EXCHANGE_RATE_NOT_CONFIGURED',
            );
        }

        return new EffectiveRateDTO(
            rate: $bcv->rate,
            source: RateSource::BCV_AUTO,
            effectiveAt: $bcv->effectiveAt,
            isTenantManualOverride: false,
        );
    }
}
