<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Persistence\Pdo\Repository;

use DateTimeInterface;
use MultiPOS\Domain\Catalog\Contract\MasterProductRepositoryInterface;
use MultiPOS\Domain\Catalog\Entity\MasterProduct;
use MultiPOS\Domain\Catalog\ValueObject\UnitOfMeasure;
use MultiPOS\Domain\Catalog\ValueObject\VerificationStatus;
use MultiPOS\Domain\Shared\ValueObject\Barcode;
use MultiPOS\Domain\Shared\ValueObject\TenantId;
use MultiPOS\Domain\Shared\ValueObject\Uuid;
use MultiPOS\Infrastructure\Persistence\Pdo\RowHydrator;
use PDO;

final readonly class PdoMasterProductRepository implements MasterProductRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {}

    public function findById(Uuid $id): ?MasterProduct
    {
        $stmt = RowHydrator::prepare($this->pdo, 'SELECT * FROM master_products WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id->value]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function findByBarcode(Barcode $barcode): ?MasterProduct
    {
        $stmt = RowHydrator::prepare($this->pdo, 'SELECT * FROM master_products WHERE barcode = :barcode LIMIT 1');
        $stmt->execute(['barcode' => $barcode->value]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function search(?string $query = null, ?VerificationStatus $status = null, int $limit = 50, int $offset = 0): array
    {
        [$whereSql, $params] = $this->buildWhere($query, $status);

        $sql = 'SELECT * FROM master_products' . $whereSql . ' ORDER BY name ASC LIMIT :limit OFFSET :offset';
        $stmt = RowHydrator::prepare($this->pdo, $sql);

        foreach ($params as $key => $val) {
            $stmt->bindValue(':' . $key, $val);
        }

        $stmt->bindValue(':limit', max(1, min(200, $limit)), PDO::PARAM_INT);
        $stmt->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();

        $results = [];

        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $results[] = $this->hydrate($row);
        }

        return $results;
    }

    public function countByFilters(?string $query = null, ?VerificationStatus $status = null): int
    {
        [$whereSql, $params] = $this->buildWhere($query, $status);

        $stmt = RowHydrator::prepare($this->pdo, 'SELECT COUNT(*) AS cnt FROM master_products' . $whereSql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? RowHydrator::int($row, 'cnt') : 0;
    }

    public function countGroupedByStatus(?string $query = null): array
    {
        [$whereSql, $params] = $this->buildWhere($query, null);

        $sql = 'SELECT verification_status, COUNT(*) AS cnt FROM master_products' . $whereSql . ' GROUP BY verification_status';
        $stmt = RowHydrator::prepare($this->pdo, $sql);
        $stmt->execute($params);

        $verified = 0;
        $pending = 0;
        $rejected = 0;

        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $st = RowHydrator::string($row, 'verification_status');
            $cnt = RowHydrator::int($row, 'cnt');

            if ($st === VerificationStatus::VERIFIED->value) {
                $verified = $cnt;
            } elseif ($st === VerificationStatus::PENDING->value) {
                $pending = $cnt;
            } elseif ($st === VerificationStatus::REJECTED->value) {
                $rejected = $cnt;
            }
        }

        return [
            'all' => $verified + $pending + $rejected,
            'verified' => $verified,
            'pending' => $pending,
            'rejected' => $rejected,
        ];
    }

    public function save(MasterProduct $product): void
    {
        $existing = $this->findById($product->id());

        $params = [
            'id' => $product->id()->value,
            'barcode' => $product->barcode()->value,
            'name' => $product->name(),
            'brand' => $product->brand(),
            'unit_of_measure' => $product->unitOfMeasure()->value,
            'base_category' => $product->baseCategory(),
            'short_description' => $product->shortDescription(),
            'image_url' => $product->imageUrl(),
            'verification_status' => $product->verificationStatus()->value,
            'proposed_by_tenant_id' => $product->proposedByTenantId()?->value(),
            'rejection_reason' => $product->rejectionReason(),
            'created_at' => $product->createdAt()->format(DateTimeInterface::ATOM),
            'updated_at' => $product->updatedAt()->format(DateTimeInterface::ATOM),
        ];

        if ($existing === null) {
            $sql = <<<'SQL'
                INSERT INTO master_products (
                    id, barcode, name, brand, unit_of_measure, base_category, short_description,
                    image_url, verification_status, proposed_by_tenant_id, rejection_reason, created_at, updated_at
                ) VALUES (
                    :id, :barcode, :name, :brand, :unit_of_measure, :base_category, :short_description,
                    :image_url, :verification_status, :proposed_by_tenant_id, :rejection_reason, :created_at, :updated_at
                )
            SQL;
            RowHydrator::prepare($this->pdo, $sql)->execute($params);

            return;
        }

        unset($params['created_at']);

        $sql = <<<'SQL'
            UPDATE master_products SET
                barcode = :barcode,
                name = :name,
                brand = :brand,
                unit_of_measure = :unit_of_measure,
                base_category = :base_category,
                short_description = :short_description,
                image_url = :image_url,
                verification_status = :verification_status,
                proposed_by_tenant_id = :proposed_by_tenant_id,
                rejection_reason = :rejection_reason,
                updated_at = :updated_at
            WHERE id = :id
        SQL;
        RowHydrator::prepare($this->pdo, $sql)->execute($params);
    }

    /**
     * @return array{0: string, 1: array<string, string>}
     */
    private function buildWhere(?string $query, ?VerificationStatus $status): array
    {
        $where = [];
        $params = [];

        if ($query !== null && trim($query) !== '') {
            $like = '%' . strtolower(trim($query)) . '%';
            $where[] = '(LOWER(name) LIKE :q1 OR LOWER(brand) LIKE :q2 OR LOWER(barcode) LIKE :q3 OR LOWER(base_category) LIKE :q4 OR LOWER(COALESCE(short_description, \'\')) LIKE :q5)';
            $params['q1'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $like;
            $params['q4'] = $like;
            $params['q5'] = $like;
        }

        if ($status !== null) {
            $where[] = 'verification_status = :status';
            $params['status'] = $status->value;
        }

        $sql = $where !== [] ? ' WHERE ' . implode(' AND ', $where) : '';

        return [$sql, $params];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): MasterProduct
    {
        $proposedTenantRaw = RowHydrator::nullableString($row, 'proposed_by_tenant_id');

        return new MasterProduct(
            id: Uuid::fromString(RowHydrator::string($row, 'id')),
            barcode: Barcode::fromStored(RowHydrator::string($row, 'barcode')),
            name: RowHydrator::string($row, 'name'),
            brand: RowHydrator::string($row, 'brand'),
            unitOfMeasure: UnitOfMeasure::from(RowHydrator::string($row, 'unit_of_measure')),
            baseCategory: RowHydrator::string($row, 'base_category'),
            imageUrl: RowHydrator::nullableString($row, 'image_url'),
            verificationStatus: VerificationStatus::from(RowHydrator::string($row, 'verification_status')),
            createdAt: RowHydrator::dateTime($row, 'created_at'),
            updatedAt: RowHydrator::dateTime($row, 'updated_at'),
            shortDescription: RowHydrator::nullableString($row, 'short_description'),
            proposedByTenantId: $proposedTenantRaw !== null ? TenantId::fromString($proposedTenantRaw) : null,
            rejectionReason: RowHydrator::nullableString($row, 'rejection_reason'),
        );
    }
}
