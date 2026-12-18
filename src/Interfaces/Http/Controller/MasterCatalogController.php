<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http\Controller;

use MultiPOS\Application\Catalog\DTO\ProposeMasterProductInput;
use MultiPOS\Application\Catalog\UseCase\CurateMasterProductUseCase;
use MultiPOS\Application\Catalog\UseCase\ProposeMasterProductUseCase;
use MultiPOS\Application\Catalog\UseCase\SearchMasterCatalogUseCase;
use MultiPOS\Application\Catalog\UseCase\UpdateMasterProductUseCase;
use MultiPOS\Domain\Catalog\ValueObject\UnitOfMeasure;
use MultiPOS\Domain\Catalog\ValueObject\VerificationStatus;
use MultiPOS\Domain\Shared\Exception\InvalidValueException;
use MultiPOS\Domain\Shared\ValueObject\Barcode;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Domain\Tenancy\Contract\TenantRepositoryInterface;
use MultiPOS\Interfaces\Http\JsonResponder;
use MultiPOS\Interfaces\Http\Request;
use MultiPOS\Interfaces\Http\Response;
use MultiPOS\Interfaces\Http\Validation\InputValidator;

final readonly class MasterCatalogController
{
    public function __construct(
        private SearchMasterCatalogUseCase $searchUseCase,
        private ProposeMasterProductUseCase $proposeUseCase,
        private CurateMasterProductUseCase $curateUseCase,
        private UpdateMasterProductUseCase $updateUseCase,
        private TenantRepositoryInterface $tenantRepository,
    ) {}

    public function search(Request $request): Response
    {
        $q = $request->queryParam('q');
        $statusRaw = $request->queryParam('status');
        $status = $statusRaw !== null && trim($statusRaw) !== '' ? VerificationStatus::tryFrom(strtoupper(trim($statusRaw))) : null;
        $page = max(1, (int) ($request->queryParam('page') ?? '1'));
        $perPage = max(1, min(100, (int) ($request->queryParam('per_page') ?? '20')));

        $result = $this->searchUseCase->execute($q, $status, $page, $perPage);

        return JsonResponder::ok(
            data: array_map(
                static fn($item): array => JsonResponder::masterProduct($item->product, $item->proposedByTenantName),
                $result->items,
            ),
            statusCode: 200,
            meta: [
                'page' => $result->page,
                'per_page' => $result->perPage,
                'total' => $result->total,
                'total_pages' => $result->totalPages,
                'counts' => JsonResponder::masterCatalogCounts($result->counts),
            ],
        );
    }

    public function propose(Request $request): Response
    {
        $context = $request->requireContext();
        $unitRaw = InputValidator::optionalString($request->body, 'unit_of_measure') ?? 'UNIT';
        $unit = UnitOfMeasure::tryFrom($unitRaw);

        if ($unit === null) {
            throw new InvalidValueException(sprintf('Unidad de medida invalida: "%s".', $unitRaw));
        }

        $internalWithoutEan = InputValidator::optionalBool($request->body, 'internal_without_ean', false) ?? false;
        $barcodeRaw = InputValidator::optionalString($request->body, 'barcode');
        $barcode = (!$internalWithoutEan && $barcodeRaw !== null) ? Barcode::fromString($barcodeRaw) : null;

        $input = new ProposeMasterProductInput(
            barcode: $barcode,
            name: InputValidator::requireString($request->body, 'name'),
            brand: InputValidator::requireString($request->body, 'brand'),
            unitOfMeasure: $unit,
            baseCategory: InputValidator::requireString($request->body, 'base_category'),
            imageUrl: InputValidator::optionalString($request->body, 'image_url'),
            shortDescription: InputValidator::optionalString($request->body, 'short_description'),
            internalWithoutEan: $internalWithoutEan,
        );

        $product = $this->proposeUseCase->execute($context->role(), $input, $context->tenantId());
        $proposedName = $product->proposedByTenantId() !== null
            ? $this->tenantRepository->findById($product->proposedByTenantId())?->businessName()
            : null;

        return JsonResponder::ok(JsonResponder::masterProduct($product, $proposedName), 201);
    }

    public function curate(Request $request): Response
    {
        $context = $request->requireContext();
        $id = Uuid::fromString($request->routeParam('id'));
        $statusRaw = strtoupper(InputValidator::requireString($request->body, 'verification_status'));
        $status = VerificationStatus::tryFrom($statusRaw);

        if ($status === null) {
            throw new InvalidValueException(sprintf('Estado de verificacion invalido: "%s".', $statusRaw));
        }

        $reason = InputValidator::optionalString($request->body, 'rejection_reason')
            ?? InputValidator::optionalString($request->body, 'reason');

        $product = $this->curateUseCase->execute($context->role(), $context->userId(), $id, $status, $reason);
        $proposedName = $product->proposedByTenantId() !== null
            ? $this->tenantRepository->findById($product->proposedByTenantId())?->businessName()
            : null;

        return JsonResponder::ok(JsonResponder::masterProduct($product, $proposedName));
    }

    public function update(Request $request): Response
    {
        $context = $request->requireContext();
        $id = Uuid::fromString($request->routeParam('id'));
        $unitRaw = InputValidator::optionalString($request->body, 'unit_of_measure') ?? 'UNIT';
        $unit = UnitOfMeasure::tryFrom($unitRaw);

        if ($unit === null) {
            throw new InvalidValueException(sprintf('Unidad de medida invalida: "%s".', $unitRaw));
        }

        $internalWithoutEan = InputValidator::optionalBool($request->body, 'internal_without_ean', false) ?? false;
        $barcodeRaw = InputValidator::optionalString($request->body, 'barcode');
        $newBarcode = null;

        if ($internalWithoutEan) {
            $newBarcode = Barcode::internalFromUuid($id);
        } elseif ($barcodeRaw !== null) {
            $newBarcode = Barcode::fromString($barcodeRaw);
        }

        $product = $this->updateUseCase->execute(
            actorRole: $context->role(),
            actorUserId: $context->userId(),
            masterProductId: $id,
            name: InputValidator::requireString($request->body, 'name'),
            brand: InputValidator::requireString($request->body, 'brand'),
            unitOfMeasure: $unit,
            baseCategory: InputValidator::requireString($request->body, 'base_category'),
            imageUrl: InputValidator::optionalString($request->body, 'image_url'),
            shortDescription: InputValidator::optionalString($request->body, 'short_description'),
            newBarcode: $newBarcode,
        );

        $proposedName = $product->proposedByTenantId() !== null
            ? $this->tenantRepository->findById($product->proposedByTenantId())?->businessName()
            : null;

        return JsonResponder::ok(JsonResponder::masterProduct($product, $proposedName));
    }
}
