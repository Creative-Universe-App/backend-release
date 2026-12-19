<?php

namespace App\Services\Portal;

use App\Services\Design\DesignRequestAccess;
use App\Services\Messages\PortalMessageAccess;
use App\Services\Notifications\NotificationDestination;
use App\Services\Support\SupportTicketAccess;
use Illuminate\Support\Facades\DB;

final class PortalHomeProjection
{
    public function __construct(
        private PortalAccountAccess $access,
        private NotificationDestination $notificationDestinations,
        private DesignRequestAccess $designAccess,
        private PortalMessageAccess $messageAccess,
        private SupportTicketAccess $ticketAccess,
    ) {}

    public function forAccount(array $current, array $target): array
    {
        $home = [
            'id' => $current['user']->id,
            'name' => $current['user']->name,
            'role' => $current['role'],
            'account' => route('portal.account.profile', absolute: false),
            'notifications' => route('portal.notifications.index', absolute: false),
            'messages' => route('portal.messages.index', absolute: false),
            'support_tickets' => '/api/portal/support/tickets',
            'support_guides' => '/api/portal/support/guides',
            'permissions' => $current['role'] === 'member' && $this->access->activeHrdGrant($current['user']->id)->exists()
                ? [PortalAccountAccess::HRD_ASSESSMENT] : [],
        ];
        if (in_array($current['role'], ['admin', ...CreativeRoleGroups::CREATIVE_LEADERS], true)) {
            $home['support_queue'] = '/api/portal/support/tickets/queue';
            $home['support_summary'] = '/api/portal/support/tickets/summary';
            $home['creative_applications'] = ['pending_count' => $this->access->pendingCreativeApplications()->count(),
                'destination' => route('portal.creative-approvals', absolute: false)];
            $home['login_ticket_queue'] = route('portal.support.login-queue', absolute: false);
        }
        if (in_array($current['role'], CreativeRoleGroups::CREATIVE_LEADERS, true)) {
            $home['leadership_dashboard'] = '/api/portal/dashboard/leadership';
        }
        if ($current['role'] === 'admin') {
            $home['admin_dashboard'] = '/api/portal/dashboard/admin';
            $home['operations_activity'] = '/api/portal/operations/activity';
            $home['database_health'] = '/api/portal/operations/database-health';
        }
        $home['required_actions'] = DB::table('support_tickets')->where('reporter_user_id', $current['user']->id)->where('status', 'waiting')
            ->whereNotExists(DB::table('messages')->whereColumn('messages.conversation_id', 'support_tickets.conversation_id')
                ->whereColumn('messages.sender_id', 'support_tickets.reporter_user_id')
                ->whereRaw('messages.id > COALESCE(support_tickets.waiting_after_message_id, 0)'))
            ->orderBy('id')->limit(25)->get(['id', 'summary'])->map(fn (object $ticket) => [
                'action' => 'reply_to_ticket', 'ticket_id' => $ticket->id, 'summary' => $ticket->summary,
                'destination' => '/api/portal/support/tickets/'.$ticket->id,
            ]);
        if ($this->access->canOrderOdcs($current['role'])) {
            $home['design_drafts'] = route('portal.design.drafts.index', absolute: false);
        }
        if (isset($home['design_drafts']) || $current['role'] === 'creative_designer') {
            $home['design_requests'] = route('portal.design.requests.index', absolute: false);
        }
        $modules = [];
        if (isset($home['design_requests'])) {
            $modules['design'] = ['destination' => $home['design_requests']];
        }
        if (in_array($current['role'], [...CreativeRoleGroups::CREATIVE_LEADERS, ...CreativeRoleGroups::CREATIVE_AGENTS], true)) {
            $modules['creative_space'] = ['destination' => '/api/portal/creative-space/directory'];
        }
        if (in_array($current['role'], ['admin', ...CreativeRoleGroups::CREATIVE_LEADERS], true)) {
            $modules['forms'] = ['destination' => '/api/portal/forms/drafts'];
        }
        if (in_array($current['role'], ['member', 'admin', 'manager'], true)) {
            $modules['production_requests'] = ['destination' => '/api/portal/odcs/production/requests'];
        }
        if ($this->access->canViewRetailBranding($current)) {
            $modules['retail_branding'] = ['destination' => '/api/portal/retail/stores'];
        }
        if (in_array($current['role'], CreativeRoleGroups::CREATIVE_LEADERS, true)
            || DB::table('retail_kv_people')->where('user_id', $current['user']->id)
                ->whereIn('role', $current['role'] === 'creative_designer' ? ['designer', 'cc'] : ['cc'])->exists()) {
            $modules['retail_kv'] = ['destination' => '/api/portal/retail/tasks'];
        }
        if (in_array($current['role'], CreativeRoleGroups::CREATIVE_LEADERS, true)
            || $this->access->activePermission($current['user']->id, 'retail.performance.view')->exists()) {
            $modules['retail_performance'] = ['destination' => '/api/portal/retail/performance', 'required_query' => ['from', 'to']];
        }
        $home['modules'] = (object) $modules;
        $home['active_work'] = [];
        if (in_array($current['role'], DesignRequestAccess::DESIGNER_ROLES, true)) {
            $home['active_work'] = $this->designAccess->visible($current)
                ->where('requests.designer_id', $current['user']->id)->whereNotNull('requests.accepted_at')
                ->whereNotIn('requests.status', ['completed', 'cancelled'])
                ->join('design_request_briefs as briefs', fn ($join) => $join->on('briefs.design_request_id', '=', 'requests.id')->on('briefs.version', '=', 'requests.brief_version'))
                ->orderBy('requests.id')->limit(25)->get(['requests.id', 'requests.status', 'briefs.title'])
                ->map(fn (object $task) => ['module' => 'design', 'id' => $task->id, 'title' => $task->title, 'status' => $task->status,
                    'destination' => route('portal.design.requests.show', ['design' => $task->id], false)]);
        }

        if (isset($target['target_type'])) {
            $id = (int) $target['target_id'];
            $destination = match ($target['target_type']) {
                'notification' => $this->notificationDestinations->forNotification($current, $id),
                'conversation' => $this->messageAccess->canRead($current, $id)
                    ? route('portal.messages.history', ['conversation' => $id], false) : null,
                'design_request' => $this->designAccess->visible($current)->where('requests.id', $id)->exists()
                    ? route('portal.design.requests.show', ['design' => $id], false) : null,
                'support_ticket' => $this->ticketAccess->visibleTo($current, $id)
                    ? '/api/portal/support/tickets/'.$id : null,
            };
            $home['resume'] = $destination !== null
                ? ['status' => 'available', 'destination' => $destination, 'method' => 'GET']
                : ['status' => 'unavailable'];
        }

        return $home;
    }
}
