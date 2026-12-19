<?php

namespace App\Services\Portal;

enum PortalAccessState: string
{
    case OnboardingRequired = 'onboarding_required';
    case Pending = 'pending';
    case Completed = 'completed';
}
