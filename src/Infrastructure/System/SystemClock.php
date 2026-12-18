<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\System;

use DateTimeImmutable;
use DateTimeZone;
use MultiPOS\Domain\Shared\Contract\ClockInterface;

final readonly class SystemClock implements ClockInterface
{
    private DateTimeZone $timezone;

    public function __construct(string $timezone = 'America/Caracas')
    {
        $this->timezone = new DateTimeZone($timezone);
    }

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', $this->timezone);
    }
}
