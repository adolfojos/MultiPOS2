<?php

declare(strict_types=1);

namespace MultiPOS\Domain\Sales\ValueObject;

enum TicketFormat: string
{
    case HTML = 'html';
    case PLAIN_TEXT = 'text';
}
