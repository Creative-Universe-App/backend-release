<?php

namespace App\Services\Design;

use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalRole;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class DesignRequestAccess
{
    public const DESIGNER_ROLES = [PortalRole::CreativeDesigner->value, PortalRole::Spv->value];

    public function __construct(private PortalAccountAccess $accounts) {}

    public function requests(): Builder
    {
        return DB::table('design_requests as requests')->join('design_request_drafts as drafts', 'drafts.id', '=', 'requests.draft_id');
    }

    public function task(int $design, bool $lock = false): object
    {
        $row = $this->requests()->where('requests.id', $design)
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->first(['requests.*', 'drafts.user_id']);
        abort_if($row === null, 404);

        return $row;
    }

    public function lockAssignedTask(PortalActor|array $current, int $design): object
    {
        $current = $this->completedActor($current);
        abort_unless(in_array($current->roleValue(), self::DESIGNER_ROLES, true), 403);
        $task = $this->task($design, lock: true);
        abort_unless($task->designer_id === $current->user->id, 404);

        return $task;
    }

    public function supervised(PortalActor|array $current): Builder
    {
        abort_unless($this->completedActor($current)->isCreativeLeader(), 403);

        return $this->requests();
    }

    public function visible(PortalActor|array $current): Builder
    {
        $current = $this->completedActor($current);
        $actor = $current->user->id;

        return $this->requests()->where(function (Builder $query) use ($actor, $current): void {
            $query->where('drafts.user_id', $actor);
            if (in_array($current->roleValue(), self::DESIGNER_ROLES, true)) {
                $query->orWhere('requests.designer_id', $actor);
            }
        });
    }

    public function openRequestsFor(int $designer): array
    {
        return DB::table('design_requests')->where('designer_id', $designer)
            ->whereNotIn('status', [DesignRequestStatus::Completed->value, DesignRequestStatus::Cancelled->value])->pluck('id')->all();
    }

    private function completedActor(PortalActor|array $actor): PortalActor
    {
        if (is_array($actor)) {
            abort_unless($actor['state'] === PortalAccessState::Completed->value, 403);

            return PortalActor::fromSessionArray($actor);
        }

        abort_unless($actor->state === PortalAccessState::Completed, 403);

        return $actor;
    }

    public function withBrief(Builder $requests): Builder
    {
        return $requests->join('design_request_briefs as briefs', fn ($join) => $join->on('briefs.design_request_id', '=', 'requests.id')
            ->on('briefs.version', '=', 'requests.brief_version'));
    }

    public function find(int $id, ?Builder $requests = null, bool $lock = false): object
    {
        $row = $this->withBrief($requests ?? $this->requests())->where('requests.id', $id)
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->first(['requests.*', 'drafts.user_id', 'briefs.title', 'briefs.brief', 'drafts.mode', 'briefs.reference_links']);
        abort_if($row === null, 404);

        return $row;
    }

    public function assigned(PortalActor $current, int $design, bool $lock = false): object
    {
        abort_unless($current->state === PortalAccessState::Completed && in_array($current->roleValue(), DesignRequestAccess::DESIGNER_ROLES, true), 403);
        $row = $this->find($design, lock: $lock);
        abort_unless($row->designer_id === $current->user->id, 404);

        return $row;
    }

    public function owner(PortalActor $current): int
    {
        abort_unless($current->state === PortalAccessState::Completed && $this->accounts->canOrderOdcs($current->roleValue()), 403);

        return $current->user->id;
    }

    public function replacementLinks(int $design): array
    {
        $links = DB::table('design_replacement_proposals')->where('status', 'approved');

        return [
            'replaces_design_id' => (clone $links)->where('replacement_design_id', $design)->value('original_design_id'),
            'replacement_design_id' => $links->where('original_design_id', $design)->value('replacement_design_id'),
        ];
    }

    public function paginateVisible(PortalActor $actor, ?string $status): LengthAwarePaginator
    {
        return $this->withBrief($this->visible($actor))
            ->when($status !== null, fn (Builder $query) => $query->where('requests.status', $status))
            ->orderByDesc('requests.id')->paginate(25, ['requests.id', 'requests.status', 'requests.designer_id', 'briefs.title', 'requests.target_date']);
    }

    public function briefHistory(PortalActor $actor, int $design): LengthAwarePaginator
    {
        $this->find($design, $this->visible($actor));
        $versions = DB::table('design_request_briefs')->where('design_request_id', $design)->orderByDesc('version')
            ->paginate(25, ['version', 'title', 'brief', 'reference_links', 'author_id', 'created_at'])
            ->through(function (object $version): object {
                $version->reference_links = json_decode($version->reference_links ?? '[]', true, flags: JSON_THROW_ON_ERROR);

                return $version;
            });

        return $versions;
    }

    public function readable(PortalActor $current, int $design): object
    {
        abort_unless($current->state === PortalAccessState::Completed, 403);
        if (in_array($current->roleValue(), [PortalRole::Admin->value, ...CreativeRoleGroups::CREATIVE_LEADERS], true)) {
            return $this->task($design);
        }
        $row = $this->visible($current)->where('requests.id', $design)->first(['requests.*', 'drafts.user_id']);
        abort_if($row === null, 404);

        return $row;
    }
}
