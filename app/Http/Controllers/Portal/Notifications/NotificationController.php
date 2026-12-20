<?php

namespace App\Http\Controllers\Portal\Notifications;

use App\Services\Notifications\NotificationDestination;
use App\Services\Notifications\PortalNotificationDelivery;
use App\Services\Notifications\PortalNotificationStore;
use App\Services\Portal\PortalSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Broadcast;

final class NotificationController
{
    public function __construct(
        private PortalSession $sessions,
        private PortalNotificationStore $store,
        private NotificationDestination $destinations,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);
        $own = $this->store->recipientQuery($current);
        $count = (clone $own)->whereNull('read_at')->count();
        $filters = $request->validate(['unread' => ['sometimes', 'boolean']]);
        $notifications = $own->join('notifications', 'notifications.id', '=', 'notification_recipients.notification_id')
            ->when($filters['unread'] ?? false, fn (Builder $query) => $query->whereNull('read_at'))
            ->orderByDesc('notifications.id')->paginate(25, ['notifications.id', 'type', 'created_at', 'read_at']);

        return response()->json(['unread_count' => $count, 'notifications' => $notifications]);
    }

    public function read(Request $request, int $notification): Response
    {
        $input = $request->validate(['read' => ['sometimes', 'boolean']]);
        $read = (bool) ($input['read'] ?? true);
        $this->sessions->transaction($request, function (array $current) use ($notification, $read): void {
            $item = $this->store->recipientQuery($current)->where('notification_id', $notification);
            abort_if($item->doesntExist(), 404);
            $item->when($read, fn (Builder $query) => $query->whereNull('read_at'))
                ->update(['read_at' => $read ? now() : null]);
        });

        return response()->noContent();
    }

    public function dismiss(Request $request, int $notification): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($notification): void {
            $item = $this->store->recipientQuery($current, includeDismissed: true)->where('notification_id', $notification);
            abort_if($item->doesntExist(), 404);
            $item->whereNull('dismissed_at')->update(['dismissed_at' => now()]);
        });

        return response()->noContent();
    }

    public function readAll(Request $request): Response
    {
        $this->sessions->transaction($request, fn (array $current) => $this->store->recipientQuery($current)->whereNull('read_at')->update(['read_at' => now()]));

        return response()->noContent();
    }

    public function open(Request $request, int $notification): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($notification): JsonResponse {
            $own = $this->store->recipientQuery($current)->where('notification_id', $notification);
            $item = (clone $own)->join('notifications', 'notifications.id', '=', 'notification_recipients.notification_id')
                ->first(['notifications.type', 'notifications.target', 'notifications.event_key']);
            abort_if($item === null, 404);
            $own->whereNull('read_at')->update(['read_at' => now()]);
            $destination = $this->destinations->forItem($current, $item);

            return $destination === null
                ? response()->json(['code' => 'target_unavailable'], 404)
                : response()->json(['destination' => $destination]);
        });
    }

    public function authorizeChannel(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);
        abort_unless($current['state'] === 'completed', 403);
        $data = $request->validate([
            'channel_name' => ['required', 'string', 'max:100'],
            'socket_id' => ['required', 'string', 'max:40', 'regex:/^\d+\.\d+$/D'],
        ]);
        abort_unless($data['channel_name'] === PortalNotificationDelivery::channel($current['user']->id), 403);
        abort_unless(PortalNotificationDelivery::enabled(), 503, 'Portal broadcasts are unavailable.');

        return response()->json(Broadcast::connection('pusher')->validAuthenticationResponse($request, true));
    }
}
