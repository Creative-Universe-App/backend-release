<?php

namespace App\Services\Notifications;

use App\Services\Design\DesignRequestAccess;
use App\Services\Messages\PortalMessageAccess;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Retail\RetailKvAccess;
use App\Services\Support\LoginTicketAccess;
use App\Services\Support\SupportTicketAccess;
use Illuminate\Support\Facades\DB;

final class NotificationDestination
{
    public function __construct(
        private PortalNotificationStore $store,
        private LoginTicketAccess $loginTickets,
        private PortalMessageAccess $messages,
        private DesignRequestAccess $design,
        private RetailKvAccess $retail,
        private SupportTicketAccess $supportTickets,
    ) {}

    public function forNotification(array $current, int $notification): ?string
    {
        $item = $this->store->recipientQuery($current)->where('notification_id', $notification)
            ->join('notifications', 'notifications.id', '=', 'notification_recipients.notification_id')
            ->first(['notifications.type', 'notifications.target', 'notifications.event_key']);

        return $item === null ? null : $this->forItem($current, $item);
    }

    public function forItem(array $current, object $item): ?string
    {
        return match ($item->type) {
            PortalNotificationStore::APPLICATION_SUBMITTED => in_array($current['role'], CreativeRoleGroups::CREATIVE_LEADERS, true)
                ? route('portal.creative-approvals', absolute: false) : null,
            PortalNotificationStore::APPLICATION_APPROVED => (string) $current['user']->id === $item->target
                ? route('portal.home', absolute: false) : null,
            PortalNotificationStore::LOGIN_TICKET_ASSIGNED => $this->loginTickets->canReview($current)
                && $this->loginTickets->reviewableTickets($current)->where('reference', $item->target)->exists()
                ? route('portal.support.login-detail', ['reference' => $item->target], false) : null,
            PortalNotificationStore::DIRECT_MESSAGE, PortalNotificationStore::DESIGN_MESSAGE => $this->messageDestination($current, $item),
            PortalNotificationStore::DESIGN_ASSIGNMENT_REVIEW_REQUIRED => $current['role'] === 'manager' && $this->design
                ->supervised($current)->where('requests.id', $item->target)->whereNotIn('requests.status', ['completed', 'cancelled'])->exists()
                ? '/api/portal/dashboard/leadership/design' : null,
            PortalNotificationStore::PRODUCTION_ASSIGNMENT_REVIEW_REQUIRED => $current['role'] === 'manager' && DB::table('production_requests')
                ->where('id', $item->target)->whereNotNull('submitted_at')->whereNotIn('status', ['completed', 'cancelled'])->exists()
                ? '/api/portal/odcs/production/requests/'.$item->target : null,
            PortalNotificationStore::DESIGN_BRIEF_READY, PortalNotificationStore::DESIGN_BRIEF_RETURNED, PortalNotificationStore::DESIGN_BRIEF_ACCEPTED,
            PortalNotificationStore::DESIGN_OUTPUT_READY, PortalNotificationStore::DESIGN_OUTPUT_DECIDED,
            PortalNotificationStore::DESIGN_CANCELLED, PortalNotificationStore::DESIGN_CANCELLATION_REJECTED => $this->design
                ->visible($current)->where('requests.id', $item->target)->exists()
                ? route('portal.design.requests.show', ['design' => $item->target], false) : null,
            PortalNotificationStore::RETAIL_KV_UPDATED => $this->retail->canView($current, (int) $item->target)
                ? route('portal.retail.tasks.show', ['task' => $item->target], false) : null,
            PortalNotificationStore::SUPPORT_UPDATED => $this->supportTickets->visibleTo($current, $item->target)
                ? '/api/portal/support/tickets/'.$item->target : null,
            default => null,
        };
    }

    private function messageDestination(array $current, object $item): ?string
    {
        $conversation = (int) $item->target;
        if (! $this->messages->canRead($current, $conversation)) {
            return null;
        }
        $history = route('portal.messages.history', ['conversation' => $conversation], false);
        if (preg_match('/^(?:direct|support|design)-message:([1-9][0-9]*)$/D', $item->event_key, $match)
            && DB::table('messages')->where(['id' => $match[1], 'conversation_id' => $conversation])->exists()) {
            return route('portal.messages.show', ['conversation' => $conversation, 'message' => $match[1]], false);
        }

        return $history;
    }
}
