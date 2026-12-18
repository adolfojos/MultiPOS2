<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\Persistence\Pdo;

use MultiPOS\Domain\Shared\Contract\TransactionManagerInterface;
use PDO;
use Throwable;

final readonly class PdoTransactionManager implements TransactionManagerInterface
{
    public function __construct(
        private PDO $pdo,
    ) {}

    public function transactional(callable $operation): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $operation();
        }

        $this->pdo->beginTransaction();

        try {
            $result = $operation();
            $this->pdo->commit();

            return $result;
        } catch (Throwable $exception) {
            $this->pdo->rollBack();

            throw $exception;
        }
    }
}
