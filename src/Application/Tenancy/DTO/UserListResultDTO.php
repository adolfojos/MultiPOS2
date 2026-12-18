<?php

declare(strict_types=1);

namespace MultiPOS\Application\Tenancy\DTO;

final readonly class UserListResultDTO
{
    /**
     * @param list<UserListItemDTO> $items
     */
    public function __construct(
        public array $items,
        public UserListSummaryDTO $summary,
    ) {}
}
