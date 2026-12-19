<?php

namespace App\Events;

final readonly class FixtureInboxChanged
{
    public function __construct(public int $recipientId, public int $notificationId) {}
}
