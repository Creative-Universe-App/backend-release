<?php

namespace App\Services\Production;

use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalRole;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class ProductionIntake
{
    public function __construct(private PortalAccountAccess $accounts, private ApproveVideoBrief $briefApproval) {}

    public function paginate(PortalActor $actor, ?string $kind): LengthAwarePaginator
    {
        return $this->visible($actor)
            ->join('production_request_briefs as briefs', fn ($join) => $join->on('briefs.production_request_id', '=', 'production_requests.id')
                ->on('briefs.version', '=', 'production_requests.brief_version'))
            ->when($kind !== null, fn (Builder $query) => $query->where('kind', $kind))
            ->orderByDesc('production_requests.id')->paginate(25, ['production_requests.id', 'kind', 'status', 'brief_version', 'submitted_at', 'briefs.details']);
    }

    public function store(PortalActor $current, Closure $validate, Closure $validateDetails): array
    {
        $actor = $this->orderer($current);
        $input = $validate();
        $kind = $input['kind'];
        abort_if($kind === 'video' && $current->role === PortalRole::Manager, 403);
        $details = $this->encode($validateDetails($kind, $input['details'], complete: false));
        $fingerprint = hash('sha256', "$kind:$details");
        $key = ['created_by' => $actor, 'create_key' => strtolower($input['key'])];
        $inserted = DB::table('production_requests')->insertOrIgnore($key + [
            'orderer_id' => $actor, 'kind' => $kind, 'status' => 'draft',
            'initial_fingerprint' => $fingerprint, 'created_at' => now(),
        ]);
        $task = DB::table('production_requests')->where($key)->lockForUpdate()->first();
        abort_unless($task !== null && hash_equals($task->initial_fingerprint, $fingerprint), 409);
        if ($inserted === 1) {
            $this->storeBrief($task->id, 1, $actor, $details);
        }

        return [$task, $inserted === 1];
    }

    public function updateBrief(PortalActor $current, int $production, Closure $validate, Closure $validateDetails): object
    {
        $actor = $this->orderer($current);
        $task = $this->task($current, $production, lock: true);
        abort_unless($task->orderer_id === $actor, 404);
        $input = $validate();
        $version = (int) $input['version'];
        $details = $this->encode($validateDetails($task->kind, $input['details'], complete: $task->status !== 'draft'));
        if ($task->brief_version === $version + 1 && $this->encode($this->brief($task, lock: true)) === $details) {
            return $task;
        }
        abort_unless(in_array($task->status, ['draft', 'brief_review'], true) && $task->brief_version === $version, 409);
        $this->storeBrief($production, $version + 1, $actor, $details);
        DB::table('production_requests')->where('id', $production)->update(['brief_version' => $version + 1]);
        $task->brief_version = $version + 1;

        return $task;
    }

    public function submit(PortalActor $current, int $production, Closure $validateVersion, Closure $validateDetails): object
    {
        $actor = $this->orderer($current);
        $task = $this->task($current, $production, lock: true);
        abort_unless($task->orderer_id === $actor, 404);
        $version = $validateVersion();
        abort_unless($task->brief_version === $version, 409);
        if ($task->submitted_at !== null) {
            return $task;
        }
        abort_unless($task->status === 'draft', 409);
        $validateDetails($task->kind, $this->brief($task, lock: true), complete: true);
        $task->status = $task->kind === 'video' ? 'brief_review' : 'photo_pending';
        $task->submitted_at = now()->toDateTimeString();
        DB::table('production_requests')->where('id', $production)->update(['status' => $task->status, 'submitted_at' => $task->submitted_at]);

        return $task;
    }

    public function approveVideoBrief(PortalActor $current, int $production, Closure $validateVersion): object
    {
        $task = $this->task($current, $production, lock: true);
        abort_unless($task->kind === 'video', 404);
        $actor = $current->user->id;
        $side = $task->orderer_id === $actor ? 'orderer' : 'manager';
        abort_unless($side === 'orderer' || $current->role === PortalRole::Manager, 403);
        $version = $validateVersion();
        $this->briefApproval->approve($task, $production, $version, $actor, $side);

        return $task;
    }

    public function task(PortalActor $current, int $id, bool $lock = false): object
    {
        $task = $this->visible($current)->when($lock, fn (Builder $query) => $query->lockForUpdate())->find($id);
        abort_if($task === null, 404);

        return $task;
    }

    public function brief(object $task, bool $lock = false): array
    {
        $data = DB::table('production_request_briefs')->where(['production_request_id' => $task->id, 'version' => $task->brief_version])
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->value('details');

        return json_decode($data, true, flags: JSON_THROW_ON_ERROR);
    }

    private function visible(PortalActor $current): Builder
    {
        abort_unless($current->state === PortalAccessState::Completed, 403);
        $supervisor = in_array($current->role, [PortalRole::Admin, PortalRole::Manager], true);

        return DB::table('production_requests')->where(function (Builder $query) use ($current, $supervisor): void {
            $query->where('orderer_id', $current->user->id);
            if ($supervisor) {
                $query->orWhereNotNull('submitted_at');
            }
        });
    }

    private function orderer(PortalActor $current): int
    {
        abort_unless($current->state === PortalAccessState::Completed && $this->accounts->canOrderOdcs($current->roleValue()), 403);

        return $current->user->id;
    }

    private function storeBrief(int $id, int $version, int $author, string $details): void
    {
        DB::table('production_request_briefs')->insert([
            'production_request_id' => $id, 'version' => $version, 'author_id' => $author, 'details' => $details, 'created_at' => now(),
        ]);
    }

    private function encode(array $details): string
    {
        ksort($details);

        return json_encode($details, JSON_THROW_ON_ERROR);
    }
}
