<?php

namespace App\Services\Notifications;

use App\Services\Development\DevelopmentProfile;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class PortalNotificationDelivery
{
    private const MAX_ATTEMPTS = 4;

    public static function enabled(): bool
    {
        return DevelopmentProfile::sqliteAdminEnabled() && config('app.development_portal') === true
            && config('broadcasting.default') === 'pusher'
            && config('broadcasting.connections.pusher.options.useTLS') === true
            && filled(config('broadcasting.connections.pusher.key'))
            && filled(config('broadcasting.connections.pusher.secret'))
            && filled(config('broadcasting.connections.pusher.app_id'));
    }

    public static function channel(int $user): string
    {
        return 'private-portal.users.'.$user;
    }

    /** @return array{sent: int, failed: int} */
    public function drain(int $limit): array
    {
        $sent = 0;
        $failed = 0;
        if (! self::enabled()) {
            return compact('sent', 'failed');
        }
        foreach ($this->ready()->orderBy('id')->limit($limit)->get() as $delivery) {
            $lease = (string) Str::uuid();
            $claimed = $this->ready()->where('id', $delivery->id)->update([
                'lease_token' => $lease, 'lease_expires_at' => now()->addMinute(),
            ]);
            if ($claimed !== 1) {
                continue;
            }
            $owned = DB::table('notification_broadcast_deliveries')->where(['id' => $delivery->id, 'lease_token' => $lease]);
            try {
                Broadcast::connection('pusher')->broadcast([self::channel($delivery->user_id)], 'portal.notifications.changed', [
                    'notification_id' => $delivery->notification_id,
                ]);
            } catch (Throwable) {
                $failed += $owned->increment('attempts', 1, [
                    'last_failed_at' => now(), 'available_at' => now()->addMinute(), 'lease_token' => null, 'lease_expires_at' => null,
                ]);

                continue;
            }
            $sent += $owned->increment('attempts', 1, ['delivered_at' => now(), 'lease_token' => null, 'lease_expires_at' => null]);
        }

        return compact('sent', 'failed');
    }

    private function ready(): Builder
    {
        return DB::table('notification_broadcast_deliveries')->whereNull('delivered_at')
            ->where('available_at', '<=', now())->where('attempts', '<', self::MAX_ATTEMPTS)
            ->where(fn (Builder $query) => $query->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<=', now()));
    }
}
