<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Shared\Contract;

use DateTimeImmutable;

interface ClockInterface
{
    public function now(): DateTimeImmutable;
}
