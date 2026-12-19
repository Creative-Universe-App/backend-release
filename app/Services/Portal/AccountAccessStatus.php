<?php

namespace App\Services\Portal;

enum AccountAccessStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
    case Resigned = 'resigned';
}
