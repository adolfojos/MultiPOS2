<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Shared\Contract;

use MultiPOS\Domain\Shared\ValueObject\Uuid;

interface UuidGeneratorInterface
{
    public function generate(): Uuid;
}
