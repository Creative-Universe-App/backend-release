<?php

namespace App\Services\Design;

enum DesignMilestoneStatus: string
{
    case Planned = 'planned';
    case Estimated = 'estimated';
    case Confirmed = 'confirmed';
    case Completed = 'completed';
}
