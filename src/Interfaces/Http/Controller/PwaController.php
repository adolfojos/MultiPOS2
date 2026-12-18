<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http\Controller;

use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;
use MultiPOS\Infrastructure\Pwa\TenantManifestBuilder;
use MultiPOS\Interfaces\Http\Request;
use MultiPOS\Interfaces\Http\Response;

final readonly class PwaController
{
    public function __construct(
        private TenantRepositoryInterface $tenantRepository,
        private TenantManifestBuilder $manifestBuilder,
    ) {}

    public function manifest(Request $request): Response
    {
        $tenantIdParam = $request->queryParam('tenant_id');
        $tenant = null;

        if ($tenantIdParam !== null && $tenantIdParam !== '') {
            $tenant = $this->tenantRepository->findById(TenantId::fromString($tenantIdParam));
        }

        $manifest = $this->manifestBuilder->build($tenant);

        return Response::json(
            $manifest,
            200,
            ['Content-Type' => 'application/manifest+json; charset=utf-8'],
        );
    }
}
