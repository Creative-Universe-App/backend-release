<?php

namespace App\Services\Design;

enum DesignRequestStatus: string
{
    case Pending = 'pending';
    case Returned = 'returned';
    case Queued = 'queued';
    case Working = 'working';
    case Paused = 'paused';
    case SpvReview = 'spv_review';
    case SpvRevision = 'spv_revision';
    case OrdererReview = 'orderer_review';
    case MinorEstimate = 'minor_estimate';
    case MinorQueued = 'minor_queued';
    case Replacement = 'replacement';
    case Handoff = 'handoff';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}
