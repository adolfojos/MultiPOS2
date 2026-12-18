<?php

declare(strict_types=1);

namespace MultiPOS\Application\Tenancy\DTO;

final readonly class UserListSummaryDTO
{
    public function __construct(
        public int $total,
        public int $active,
        public int $inactive,
        public int $superAdmins,
        public int $tenantAdmins,
        public int $sellers,
    ) {}
}
