<?php

declare(strict_types=1);

namespace MultiPOS\Application\Catalog\UseCase;

use MultiPOS\Application\Catalog\DTO\MasterCatalogCountsDTO;
use MultiPOS\Application\Catalog\DTO\MasterProductListItemDTO;
use MultiPOS\Application\Catalog\DTO\PaginatedMasterCatalogDTO;
use MultiPOS\Domain\Catalog\Contract\MasterProductRepositoryInterface;
use MultiPOS\Domain\Catalog\ValueObject\VerificationStatus;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;

final readonly class SearchMasterCatalogUseCase
{
    public function __construct(
        private MasterProductRepositoryInterface $masterProductRepository,
        private TenantRepositoryInterface $tenantRepository,
    ) {}

    public function execute(
        ?string $query = null,
        ?VerificationStatus $status = null,
        int $page = 1,
        int $perPage = 20,
    ): PaginatedMasterCatalogDTO {
        $safePage = max(1, $page);
        $safePerPage = max(1, min(100, $perPage));
        $offset = ($safePage - 1) * $safePerPage;

        $countsRaw = $this->masterProductRepository->countGroupedByStatus($query);
        $total = $this->masterProductRepository->countByFilters($query, $status);
        $totalPages = max(1, (int) ceil($total / $safePerPage));
        $products = $this->masterProductRepository->search($query, $status, $safePerPage, $offset);

        /** @var array<string, ?string> $tenantNames */
        $tenantNames = [];
        $items = [];

        foreach ($products as $product) {
            $tenantName = null;
            $proposedId = $product->proposedByTenantId();

            if ($proposedId !== null) {
                $key = $proposedId->value();

                if (!array_key_exists($key, $tenantNames)) {
                    $tenant = $this->tenantRepository->findById($proposedId);
                    $tenantNames[$key] = $tenant?->businessName();
                }

                $tenantName = $tenantNames[$key];
            }

            $items[] = new MasterProductListItemDTO(
                product: $product,
                proposedByTenantName: $tenantName,
            );
        }

        return new PaginatedMasterCatalogDTO(
            items: $items,
            page: $safePage,
            perPage: $safePerPage,
            total: $total,
            totalPages: $totalPages,
            counts: new MasterCatalogCountsDTO(
                all: $countsRaw['all'],
                verified: $countsRaw['verified'],
                pending: $countsRaw['pending'],
                rejected: $countsRaw['rejected'],
            ),
        );
    }
}
