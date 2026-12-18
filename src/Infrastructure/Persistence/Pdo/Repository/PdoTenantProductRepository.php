<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Persistence\Pdo\Repository;

use DateTimeInterface;
use MultiPOS\Domain\Catalog\ValueObject\UnitOfMeasure;
use MultiPOS\Domain\Inventory\Contract\TenantProductRepositoryInterface;
use MultiPOS\Domain\Inventory\Entity\TenantProduct;
use MultiPOS\Domain\Shared\ValueObject\Barcode;
use MultiPOS\Domain\Shared\ValueObject\Money;
use MultiPOS\Domain\Shared\ValueObject\Percentage;
use MultiPOS\Domain\Shared\ValueObject\Sku;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Infrastructure\Persistence\Pdo\RowHydrator;
use PDO;

final readonly class PdoTenantProductRepository implements TenantProductRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {}

    public function findById(TenantId $tenantId, Uuid $id): ?TenantProduct
    {
        $stmt = RowHydrator::prepare(
            $this->pdo,
            'SELECT * FROM tenant_products WHERE tenant_id = :tenant_id AND id = :id LIMIT 1',
        );
        $stmt->execute([
            'tenant_id' => $tenantId->value(),
            'id' => $id->value,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function findBySku(TenantId $tenantId, Sku $sku): ?TenantProduct
    {
        $stmt = RowHydrator::prepare(
            $this->pdo,
            'SELECT * FROM tenant_products WHERE tenant_id = :tenant_id AND local_sku = :sku LIMIT 1',
        );
        $stmt->execute([
            'tenant_id' => $tenantId->value(),
            'sku' => $sku->value,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function findByMasterProductId(TenantId $tenantId, Uuid $masterProductId): ?TenantProduct
    {
        $stmt = RowHydrator::prepare(
            $this->pdo,
            'SELECT * FROM tenant_products WHERE tenant_id = :tenant_id AND master_product_id = :master_id LIMIT 1',
        );
        $stmt->execute([
            'tenant_id' => $tenantId->value(),
            'master_id' => $masterProductId->value,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function findByBarcode(TenantId $tenantId, Barcode $barcode): ?TenantProduct
    {
        $sql = <<<'SQL'
            SELECT tp.* FROM tenant_products tp
            LEFT JOIN master_products mp ON mp.id = tp.master_product_id
            WHERE tp.tenant_id = :tenant_id
              AND (tp.custom_barcode = :barcode OR mp.barcode = :barcode)
            LIMIT 1
        SQL;

        $stmt = RowHydrator::prepare($this->pdo, $sql);
        $stmt->execute([
            'tenant_id' => $tenantId->value(),
            'barcode' => $barcode->value,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function findAllByTenant(
        TenantId $tenantId,
        bool $onlyActive = false,
        ?string $search = null,
        int $limit = 100,
        int $offset = 0,
    ): array {
        $where = ['tp.tenant_id = :tenant_id'];
        $params = ['tenant_id' => $tenantId->value()];

        if ($onlyActive) {
            $where[] = 'tp.is_active = 1';
        }

        if ($search !== null && trim($search) !== '') {
            $like = '%' . strtolower(trim($search)) . '%';
            $where[] = '(LOWER(COALESCE(tp.custom_name, mp.name, \'\')) LIKE :q1 OR LOWER(tp.local_sku) LIKE :q2 OR COALESCE(tp.custom_barcode, mp.barcode, \'\') LIKE :q3 OR LOWER(COALESCE(tp.custom_category, mp.base_category, \'\')) LIKE :q4 OR LOWER(COALESCE(tp.custom_description, mp.short_description, \'\')) LIKE :q5)';
            $params['q1'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $like;
            $params['q4'] = $like;
            $params['q5'] = $like;
        }

        $sql = 'SELECT tp.* FROM tenant_products tp LEFT JOIN master_products mp ON mp.id = tp.master_product_id WHERE '
            . implode(' AND ', $where)
            . ' ORDER BY COALESCE(tp.custom_name, mp.name, tp.local_sku) ASC LIMIT :limit OFFSET :offset';

        $stmt = RowHydrator::prepare($this->pdo, $sql);

        foreach ($params as $key => $val) {
            $stmt->bindValue(':' . $key, $val);
        }

        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $products = [];

        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $products[] = $this->hydrate($row);
        }

        return $products;
    }

    public function findLowStockByTenant(TenantId $tenantId): array
    {
        $stmt = RowHydrator::prepare(
            $this->pdo,
            'SELECT * FROM tenant_products WHERE tenant_id = :tenant_id AND is_active = 1 AND stock_quantity <= min_stock_quantity ORDER BY stock_quantity ASC',
        );
        $stmt->execute(['tenant_id' => $tenantId->value()]);

        $products = [];

        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $products[] = $this->hydrate($row);
        }

        return $products;
    }

    public function save(TenantProduct $product): void
    {
        $existing = $this->findById($product->tenantId(), $product->id());

        $params = [
            'id' => $product->id()->value,
            'tenant_id' => $product->tenantId()->value(),
            'master_product_id' => $product->masterProductId()?->value,
            'local_sku' => $product->localSku()->value,
            'custom_name' => $product->customName(),
            'custom_barcode' => $product->customBarcode()?->value,
            'custom_brand' => $product->customBrand(),
            'custom_unit_of_measure' => $product->customUnitOfMeasure()?->value,
            'custom_category' => $product->customCategory(),
            'custom_description' => $product->customDescription(),
            'custom_image_url' => $product->customImageUrl(),
            'storage_location' => $product->storageLocation(),
            'cost_usd_cents' => $product->costUsd()->amountCents,
            'profit_margin_bps' => $product->profitMargin()->basisPoints,
            'sale_price_usd_cents' => $product->salePriceUsd()->amountCents,
            'stock_quantity' => $product->stockQuantity(),
            'min_stock_quantity' => $product->minStockQuantity(),
            'is_active' => $product->isActive() ? 1 : 0,
            'created_at' => $product->createdAt()->format(DateTimeInterface::ATOM),
            'updated_at' => $product->updatedAt()->format(DateTimeInterface::ATOM),
        ];

        if ($existing === null) {
            $sql = <<<'SQL'
                INSERT INTO tenant_products (
                    id, tenant_id, master_product_id, local_sku,
                    custom_name, custom_barcode, custom_brand, custom_unit_of_measure, custom_category,
                    custom_description, custom_image_url, storage_location,
                    cost_usd_cents, profit_margin_bps, sale_price_usd_cents,
                    stock_quantity, min_stock_quantity, is_active, created_at, updated_at
                ) VALUES (
                    :id, :tenant_id, :master_product_id, :local_sku,
                    :custom_name, :custom_barcode, :custom_brand, :custom_unit_of_measure, :custom_category,
                    :custom_description, :custom_image_url, :storage_location,
                    :cost_usd_cents, :profit_margin_bps, :sale_price_usd_cents,
                    :stock_quantity, :min_stock_quantity, :is_active, :created_at, :updated_at
                )
            SQL;
            RowHydrator::prepare($this->pdo, $sql)->execute($params);

            return;
        }

        unset($params['created_at']);

        $sql = <<<'SQL'
            UPDATE tenant_products SET
                master_product_id = :master_product_id,
                local_sku = :local_sku,
                custom_name = :custom_name,
                custom_barcode = :custom_barcode,
                custom_brand = :custom_brand,
                custom_unit_of_measure = :custom_unit_of_measure,
                custom_category = :custom_category,
                custom_description = :custom_description,
                custom_image_url = :custom_image_url,
                storage_location = :storage_location,
                cost_usd_cents = :cost_usd_cents,
                profit_margin_bps = :profit_margin_bps,
                sale_price_usd_cents = :sale_price_usd_cents,
                stock_quantity = :stock_quantity,
                min_stock_quantity = :min_stock_quantity,
                is_active = :is_active,
                updated_at = :updated_at
            WHERE tenant_id = :tenant_id AND id = :id
        SQL;
        RowHydrator::prepare($this->pdo, $sql)->execute($params);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): TenantProduct
    {
        $masterIdRaw = RowHydrator::nullableString($row, 'master_product_id');
        $customBarcodeRaw = RowHydrator::nullableString($row, 'custom_barcode');
        $customUnitRaw = RowHydrator::nullableString($row, 'custom_unit_of_measure');

        return new TenantProduct(
            id: Uuid::fromString(RowHydrator::string($row, 'id')),
            tenantId: TenantId::fromString(RowHydrator::string($row, 'tenant_id')),
            masterProductId: $masterIdRaw !== null ? Uuid::fromString($masterIdRaw) : null,
            localSku: Sku::fromString(RowHydrator::string($row, 'local_sku')),
            customName: RowHydrator::nullableString($row, 'custom_name'),
            customBarcode: $customBarcodeRaw !== null ? Barcode::fromString($customBarcodeRaw) : null,
            customBrand: RowHydrator::nullableString($row, 'custom_brand'),
            customUnitOfMeasure: $customUnitRaw !== null ? UnitOfMeasure::from($customUnitRaw) : null,
            customCategory: RowHydrator::nullableString($row, 'custom_category'),
            costUsd: Money::usd(RowHydrator::int($row, 'cost_usd_cents')),
            profitMargin: Percentage::fromBasisPoints(RowHydrator::int($row, 'profit_margin_bps')),
            salePriceUsd: Money::usd(RowHydrator::int($row, 'sale_price_usd_cents')),
            stockQuantity: RowHydrator::int($row, 'stock_quantity'),
            minStockQuantity: RowHydrator::int($row, 'min_stock_quantity'),
            active: RowHydrator::bool($row, 'is_active'),
            createdAt: RowHydrator::dateTime($row, 'created_at'),
            updatedAt: RowHydrator::dateTime($row, 'updated_at'),
            customDescription: RowHydrator::nullableString($row, 'custom_description'),
            customImageUrl: RowHydrator::nullableString($row, 'custom_image_url'),
            storageLocation: RowHydrator::nullableString($row, 'storage_location'),
        );
    }
}
