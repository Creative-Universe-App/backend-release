<?php

namespace App\Services\Messages;

use App\Services\Design\DesignRequestAccess;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalRole;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PortalMessageAccess
{
    public function __construct(private PortalAccountAccess $accounts) {}

    public function actor(array $current): int
    {
        abort_unless($current['state'] === 'completed', 403);

        return $current['user']->id;
    }

    public function writable(?string $role, ?string $other): bool
    {
        return $role !== null && $other !== null
            && ! ($role === 'member' && $other === 'member') && ! ($role === 'admin' && $other === 'admin');
    }

    public function scopeParticipation(Builder $query, array $current): Builder
    {
        $actor = $this->actor($current);

        return $query->where(function (Builder $group) use ($actor, $current): void {
            $group->where('conversations.type', 'direct')->orWhere(function (Builder $support) use ($actor, $current): void {
                $support->where('conversations.type', 'support')->whereExists(DB::table('support_tickets')
                    ->whereColumn('support_tickets.conversation_id', 'conversations.id')
                    ->where(function (Builder $participants) use ($actor, $current): void {
                        $participants->where('reporter_user_id', $actor);
                        if (in_array($current['role'], ['admin', ...CreativeRoleGroups::CREATIVE_LEADERS], true)) {
                            $participants->orWhere('assignee_user_id', $actor);
                        }
                    }));
            })->orWhere(function (Builder $design) use ($actor, $current): void {
                $design->where('conversations.type', 'design')->whereExists($this->designAssignments()
                    ->whereColumn('requests.conversation_id', 'conversations.id')
                    ->where(function (Builder $participants) use ($actor, $current): void {
                        $participants->where('drafts.user_id', $actor);
                        if (in_array($current['role'], DesignRequestAccess::DESIGNER_ROLES, true)) {
                            $participants->orWhere('requests.designer_id', $actor);
                        }
                    }));
            });
        });
    }

    public function member(array $current, int $conversation): ?object
    {
        $actor = $this->actor($current);
        $members = DB::table('conversation_members')->join('conversations', 'conversations.id', '=', 'conversation_members.conversation_id')
            ->where('conversation_members.user_id', $actor)->where('conversations.id', $conversation);

        return $this->scopeParticipation($members, $current)->first(['conversations.type', 'muted_at', 'archived_at', 'last_read_message_id']);
    }

    public function canRead(array $current, int $conversation): bool
    {
        return $this->member($current, $conversation) !== null
            || (in_array($current['role'], ['admin', ...CreativeRoleGroups::CREATIVE_LEADERS], true)
                && $this->designAssignments()->where('requests.conversation_id', $conversation)->exists());
    }

    public function designAssignment(int $conversation): ?object
    {
        return $this->designAssignments()->where('requests.conversation_id', $conversation)->first(['drafts.user_id', 'requests.designer_id', 'requests.status']);
    }

    private function designAssignments(): Builder
    {
        return DB::table('design_requests as requests')->join('design_request_drafts as drafts', 'drafts.id', '=', 'requests.draft_id')
            ->whereNotNull('requests.accepted_at');
    }

    public function referenceDestination(PortalActor $current, string $type, int $id): ?string
    {
        $staff = in_array($current->roleValue(), [PortalRole::Admin->value, ...CreativeRoleGroups::CREATIVE_LEADERS], true);

        return match ($type) {
            'support_ticket' => DB::table('support_tickets')->where('id', $id)
                ->when(! $staff, fn (Builder $query) => $query->where('reporter_user_id', $current->user->id))->exists()
                ? '/api/portal/support/tickets/'.$id : null,
            'creative_application' => $staff && $this->accounts->pendingCreativeApplications()->where('users.id', $id)->exists()
                ? '/api/portal/creative-approvals/'.$id : null,
            default => null,
        };
    }
}
