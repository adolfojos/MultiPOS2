<?php

declare(strict_types=1);

namespace MultiPOS\Application\Tenancy\DTO;

final readonly class DeleteUserResultDTO
{
    public function __construct(
        public string $userId,
        public string $mode,
        public string $message,
    ) {}
}
