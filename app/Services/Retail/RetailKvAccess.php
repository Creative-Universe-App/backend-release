<?php

namespace App\Services\Retail;

use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalRole;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class RetailKvAccess
{
    public function __construct(private PortalAccountAccess $accounts) {}

    public function visible(array $current): Builder
    {
        abort_unless($current['state'] === 'completed', 403);
        $query = DB::table('retail_kv_tasks')->select(['id', 'store_id', 'vendor_id', 'title', 'vendor_pic', 'deadline', 'status', 'sent_at', 'created_at']);
        if (! in_array($current['role'], CreativeRoleGroups::CREATIVE_LEADERS, true)) {
            $query->whereIn('id', DB::table('retail_kv_people')->where('user_id', $current['user']->id)
                ->whereIn('role', $current['role'] === 'creative_designer' ? ['designer', 'cc'] : ['cc'])->select('task_id'));
        }

        return $query;
    }

    public function canView(array $current, int $task): bool
    {
        return $this->visible($current)->where('id', $task)->exists();
    }

    public function details(PortalActor $current, int $task): object
    {
        $row = $this->visible($current->toSessionArray())->find($task);
        abort_if($row === null, 404);
        $row->people = DB::table('retail_kv_people')->where('task_id', $task)->orderBy('role')->orderBy('user_id')->get(['user_id', 'role']);
        $row->files = DB::table('retail_kv_files')->where('task_id', $task)->orderBy('id')->get(['id', 'kind', 'version', 'name', 'mime_type', 'created_at']);
        $row->history = DB::table('retail_kv_events')->where('task_id', $task)->orderBy('id')->get(['actor_id', 'type', 'details', 'created_at'])
            ->map(function (object $event): object {
                $event->details = json_decode($event->details, true, flags: JSON_THROW_ON_ERROR);

                return $event;
            });

        return $row;
    }

    public function designers(PortalActor $current, Closure $validate): LengthAwarePaginator
    {
        abort_unless($current->state === PortalAccessState::Completed && in_array($current->roleValue(), [PortalRole::Admin->value, PortalRole::Manager->value], true), 403);
        $input = $validate();
        $designers = $this->accounts->activeAccounts()->where('user_roles.role', PortalRole::CreativeDesigner->value)
            ->when(isset($input['q']), fn (Builder $query) => $query->whereLike('users.name', '%'.$input['q'].'%'))
            ->orderBy('users.name')->orderBy('users.id')->paginate(25, ['users.id', 'users.name']);

        return $designers;
    }
}
