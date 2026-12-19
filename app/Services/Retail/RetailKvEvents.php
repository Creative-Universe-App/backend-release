<?php

namespace App\Services\Retail;

use App\Services\Notifications\PortalNotificationStore;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalAccountAccess;
use Illuminate\Support\Facades\DB;

final class RetailKvEvents
{
    public function __construct(private PortalAccountAccess $accounts, private PortalNotificationStore $notifications) {}

    public function record(int $task, int $actor, string $type, array $details): void
    {
        $id = DB::table('retail_kv_events')->insertGetId(['task_id' => $task, 'actor_id' => $actor, 'type' => $type, 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now()]);
        $recipients = DB::table('retail_kv_people')->where('task_id', $task)->where('user_id', '!=', $actor)->distinct()->pluck('user_id')->all();
        $leaders = $this->accounts->activeAccounts()->whereIn('user_roles.role', CreativeRoleGroups::CREATIVE_LEADERS)
            ->where('users.id', '!=', $actor)->pluck('users.id')->all();
        $recipients = array_merge($recipients, $leaders);
        $this->notifications->retailEvent($task, $id, $recipients);
    }
}
