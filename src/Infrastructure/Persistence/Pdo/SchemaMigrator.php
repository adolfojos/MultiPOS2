<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Persistence\Pdo;

use PDO;
use RuntimeException;

final readonly class SchemaMigrator
{
    public function __construct(
        private PDO $pdo,
    ) {}

    public function migrateFromFile(string $sqlFilePath): void
    {
        if (!is_file($sqlFilePath)) {
            throw new RuntimeException(sprintf('Archivo de migracion no encontrado: %s', $sqlFilePath));
        }

        $sql = file_get_contents($sqlFilePath);

        if ($sql === false) {
            throw new RuntimeException(sprintf('No se pudo leer el archivo de migracion: %s', $sqlFilePath));
        }

        $statements = array_filter(
            array_map('trim', explode(';', $sql)),
            static fn(string $stmt): bool => $stmt !== '',
        );

        foreach ($statements as $statement) {
            $this->pdo->exec($statement);
        }
    }
}
