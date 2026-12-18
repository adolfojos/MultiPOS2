<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Shared\Contract;

interface TransactionManagerInterface
{
    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function transactional(callable $operation): mixed;
}
