<?php

namespace App\Services\Design;

use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class SpecialDesignWork
{
    public function __construct(private PortalAccountAccess $accounts) {}

    public function grant(PortalActor $current, string $category, int $account, bool $revoke): void
    {
        abort_unless($this->leader($current), 403);
        $key = ['designer_id' => $account, 'category' => $category];
        if ($revoke) {
            DB::table('design_external_grants')->where($key)->whereNull('revoked_at')->update(['revoked_at' => now(), 'changed_by' => $current->user->id]);

            return;
        }
        abort_unless($this->externalCategory($category) && $this->designer($account), 422);
        DB::table('design_external_grants')->updateOrInsert($key, ['granted_at' => now(), 'revoked_at' => null, 'changed_by' => $current->user->id]);
    }

    public function store(PortalActor $current, Closure $validate): array
    {
        abort_unless($current->state === PortalAccessState::Completed, 403);
        $input = $validate();
        $actor = $current->user->id;
        $category = $input['category'] ?? null;
        abort_unless($input['kind'] === 'external' ? $this->allowedExternal($current, $category) : $this->leader($current), 403);
        $key = ['created_by' => $actor, 'action_key' => strtolower($input['key'])];
        $details = ['kind' => $input['kind'], 'title' => $input['title'], 'brief' => $input['brief'], 'category' => $category,
            'requires_ceo_acc' => (int) ($input['requires_ceo_acc'] ?? false)];
        $old = DB::table('design_special_work')->where($key)->first(['id', ...array_keys($details)]);
        if ($old !== null) {
            abort_unless(array_intersect_key((array) $old, $details) === $details, 409);

            return [['id' => $old->id], false];
        }
        $id = DB::table('design_special_work')->insertGetId($key + $details + ['created_at' => now()]);

        return [['id' => $id], true];
    }

    public function clientAcc(PortalActor $current, int $project): void
    {
        $work = $this->work($project, lock: true);
        abort_unless($work->kind === 'external' && $work->created_by === $current->user->id, 404);
        abort_unless($this->allowedExternal($current, $work->category), 403);
        if ($work->client_approved_at === null) {
            DB::table('design_special_work')->where('id', $project)->update(['client_approved_at' => now()]);
        }
    }

    public function ceoDecision(PortalActor $current, int $project, Closure $validate): void
    {
        abort_unless($this->leader($current), 403);
        $work = $this->work($project, lock: true);
        abort_unless($work->kind === 'big_project', 404);
        abort_if($work->closed_at !== null, 409);
        $input = $validate();
        if ($input['decision'] === 'approved') {
            $tasks = DB::table('design_special_milestones')->where('project_id', $project);
            abort_if(! (clone $tasks)->exists() || $tasks->where('status', '<>', DesignMilestoneStatus::Completed->value)->exists(), 409, 'Finish the project milestones before recording final approval.');
        }
        $last = DB::table('design_project_decisions')->where('project_id', $project)->latest('id')->first();
        if ($last?->decision !== $input['decision'] || $last->reference !== $input['reference']) {
            DB::table('design_project_decisions')->insert($input + ['project_id' => $project, 'actor_id' => $current->user->id, 'recorded_at' => now()]);
        }
    }

    public function close(PortalActor $current, int $project, Closure $validate): void
    {
        abort_unless($this->leader($current), 403);
        $work = $this->work($project, lock: true);
        abort_unless($work->kind === 'big_project', 404);
        $reference = $validate();
        if ($work->closed_at !== null) {
            abort_unless($work->handoff_reference === $reference, 409);

            return;
        }
        $tasks = DB::table('design_special_milestones')->where('project_id', $project);
        abort_if(! (clone $tasks)->exists() || $tasks->where('status', '<>', DesignMilestoneStatus::Completed->value)->exists(), 409, 'Finish the project milestones first.');
        $decision = DB::table('design_project_decisions')->where('project_id', $project)->latest('id')->value('decision');
        abort_if(($work->requires_ceo_acc && $decision !== 'approved') || $decision === 'changes_requested', 409, 'Record final CEO approval first.');
        DB::table('design_special_work')->where('id', $project)->update(['handoff_reference' => $reference, 'closed_by' => $current->user->id, 'closed_at' => now()]);
    }

    public function details(PortalActor $current, int $project): array
    {
        abort_unless($current->state === PortalAccessState::Completed, 403);
        $work = $this->work($project);
        $leader = $this->leader($current);
        $actor = $current->user->id;
        $tasks = DB::table('design_special_milestones')->where('project_id', $project);
        if (! $leader) {
            if ($work->kind === 'external') {
                abort_unless($work->created_by === $actor && in_array($current->roleValue(), DesignRequestAccess::DESIGNER_ROLES, true), 404);
            } else {
                abort_unless(in_array($current->roleValue(), DesignRequestAccess::DESIGNER_ROLES, true) && (clone $tasks)->where('designer_id', $actor)->exists(), 404);
                $tasks->where('designer_id', $actor);
            }
        }
        $milestones = $tasks->orderBy('id')->get();
        if ($leader) {
            $history = DB::table('design_special_milestone_history')->whereIn('milestone_id', $milestones->pluck('id'))->orderBy('revision')->get()->groupBy('milestone_id');
            $milestones->each(function (object $milestone) use ($history): void {
                $milestone->history = $history->get($milestone->id, []);
            });
        }

        return ['id' => $project, 'kind' => $work->kind, 'title' => $work->title, 'brief' => $work->brief,
            'client_approved_at' => $work->client_approved_at, 'milestones' => $milestones,
            'status' => $work->closed_at === null ? 'open' : 'completed'] + ($leader ? [
                'requires_ceo_acc' => (bool) $work->requires_ceo_acc, 'handoff_reference' => $work->handoff_reference,
                'ceo_decisions' => DB::table('design_project_decisions')->where('project_id', $project)->orderBy('id')->get(),
            ] : []);
    }

    private function work(int $id, bool $lock = false): object
    {
        $row = DB::table('design_special_work')->where('id', $id)->when($lock, fn (Builder $query) => $query->lockForUpdate())->first();
        abort_if($row === null, 404);

        return $row;
    }

    private function leader(PortalActor $current): bool
    {
        return $current->state === PortalAccessState::Completed && $current->isCreativeLeader();
    }

    private function designer(int $id): bool
    {
        return $this->accounts->activeAccounts()->where('users.id', $id)->whereIn('user_roles.role', DesignRequestAccess::DESIGNER_ROLES)->exists();
    }

    private function externalCategory(string $category): bool
    {
        return in_array($category, (array) config('app.development_design_external_categories', []), true);
    }

    private function allowedExternal(PortalActor $current, string $category): bool
    {
        return $current->state === PortalAccessState::Completed && in_array($current->roleValue(), DesignRequestAccess::DESIGNER_ROLES, true)
            && $this->externalCategory($category) && DB::table('design_external_grants')->where(['designer_id' => $current->user->id, 'category' => $category])->whereNull('revoked_at')->exists();
    }

    public function milestone(PortalActor $current, int $project, ?int $milestone, Closure $validate): array
    {
        abort_unless($this->leader($current), 403);
        $work = $this->work($project, lock: true);
        abort_unless($work->kind === 'big_project', 404);
        abort_if($work->closed_at !== null, 409);
        $rules = ['title' => ['required', 'string', 'max:180'], 'target' => ['nullable', 'date_format:Y-m-d'], 'designer_id' => ['nullable', 'integer', 'min:1']];
        $input = $validate($rules + ($milestone === null ? [] : ['revision' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000']]));
        $values = array_intersect_key($input, $rules) + ['target' => null, 'designer_id' => null];
        abort_if($values['designer_id'] !== null && ! $this->designer((int) $values['designer_id']), 422);
        $table = DB::table('design_special_milestones');
        if ($milestone === null) {
            $id = $table->insertGetId($values + ['project_id' => $project]);

            return [['id' => $id, 'revision' => 1], true];
        }
        $query = $table->where(['project_id' => $project, 'id' => $milestone]);
        $old = (clone $query)->first();
        abort_if($old === null, 404);
        abort_unless($old->revision === (int) $input['revision'], 409);
        DB::table('design_special_milestone_history')->insert(['milestone_id' => $milestone, 'actor_id' => $current->user->id,
            'designer_id' => $old->designer_id, 'title' => $old->title, 'target' => $old->target, 'revision' => $old->revision, 'reason' => $input['reason'], 'created_at' => now()]);
        abort_if($old->status === DesignMilestoneStatus::Completed->value, 409);
        $revision = $old->revision + 1;
        DB::table('design_milestone_allocations')->where('milestone_id', $milestone)->whereNull('released_at')
            ->where('work_date', '>', now('Asia/Jakarta')->toDateString())->update(['released_at' => now()]);
        $query->update($values + ['revision' => $revision, 'status' => DesignMilestoneStatus::Planned->value, 'estimated_minutes' => null]);

        return [['id' => $milestone, 'revision' => $revision], false];
    }

    public function milestoneAction(PortalActor $current, int $project, int $milestone, string $action, DesignPlanning $planning, Closure $validate): array
    {
        abort_unless($current->state === PortalAccessState::Completed && ($action === 'estimate' || $this->leader($current)), 403);
        $work = $this->work($project, lock: true);
        abort_unless($work->kind === 'big_project', 404);
        abort_if($work->closed_at !== null, 409);
        $query = DB::table('design_special_milestones')->where(['project_id' => $project, 'id' => $milestone]);
        $item = (clone $query)->lockForUpdate()->first();
        abort_if($item === null, 404);
        $input = $validate();
        if ($action === 'estimate') {
            abort_unless($item->designer_id === $current->user->id && $this->designer($item->designer_id), 403);
        }
        abort_unless($item->revision === (int) $input['revision'], 409);
        $revision = $item->revision + 1;
        if ($action === 'estimate') {
            abort_unless(in_array($item->status, [DesignMilestoneStatus::Planned->value, DesignMilestoneStatus::Estimated->value], true), 409);
            $changes = ['status' => DesignMilestoneStatus::Estimated->value, 'estimated_minutes' => (int) $input['minutes']];
        } elseif ($action === 'confirm') {
            abort_unless($item->status === DesignMilestoneStatus::Estimated->value && $item->target !== null && $item->designer_id !== null && $this->designer($item->designer_id), 409);
            $planning->lockDesigner($item->designer_id);
            $slots = $planning->revisionSlots($item->designer_id, $item->estimated_minutes, true);
            abort_if($slots === [] || array_key_last($slots) > $item->target, 409, 'Confirmed hours do not fit before the target.');
            foreach ($slots as $day => $minutes) {
                DB::table('design_milestone_allocations')->insert(['milestone_id' => $milestone, 'revision' => $revision,
                    'designer_id' => $item->designer_id, 'work_date' => $day, 'minutes' => $minutes]);
            }
            $changes = ['status' => DesignMilestoneStatus::Confirmed->value];
        } else {
            abort_unless($action === 'finish' && $item->status === DesignMilestoneStatus::Confirmed->value, 409);
            DB::table('design_milestone_allocations')->where('milestone_id', $milestone)->whereNull('released_at')
                ->where('work_date', '>', now('Asia/Jakarta')->toDateString())->update(['released_at' => now()]);
            $changes = ['status' => DesignMilestoneStatus::Completed->value];
        }
        $query->update($changes + ['revision' => $revision]);

        return ['status' => $changes['status'], 'revision' => $revision];
    }
}
