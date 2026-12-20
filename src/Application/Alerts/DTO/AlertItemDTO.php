<?php

declare(strict_types=1);

namespace MultiPOS\Application\Alerts\DTO;

final readonly class AlertItemDTO
{
    /**
     * @param array<string, mixed> $actionPayload
     */
    public function __construct(
        public string $id,
        public string $severity,
        public string $category,
        public string $code,
        public string $title,
        public string $subtitle,
        public string $badgeLabel,
        public string $occurredAt,
        public string $entityId,
        public string $actionType,
        public bool $canAct,
        public array $actionPayload = [],
    ) {}
}
