<?php

namespace App\Services\Retail;

enum RetailKvStatus: string
{
    case Pending = 'pending';
    case DraftApproved = 'draft_approved';
    case Designing = 'designing';
    case DesignApproved = 'design_approved';
    case Sent = 'sent';
    case Cancelled = 'cancelled';
}
