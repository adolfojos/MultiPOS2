<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Receivables\ValueObject;

use MultiPOS\Domain\Shared\ValueObject\PhoneNumber;

final readonly class WhatsAppReminderPayload
{
    public function __construct(
        public PhoneNumber $phoneNumber,
        public string $message,
        public string $deepLinkUrl,
    ) {}
}
