<?php

namespace App\Services\Support;

enum SupportTicketStatus: string
{
    case Open = 'open';
    case Processing = 'processing';
    case Waiting = 'waiting';
    case Resolved = 'resolved';
}
