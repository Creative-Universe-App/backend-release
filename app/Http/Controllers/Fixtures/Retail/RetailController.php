<?php

namespace App\Http\Controllers\Fixtures\Retail;

use App\Http\Controllers\Controller;

use App\Services\Fixtures\PortalPrincipal;
use App\Services\Retail\RetailBranchIdentity;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

final class RetailController extends Controller
{
    use RetailBranding;

    public function __construct(private PortalPrincipal $principal) {}

    public function createTask(Request $request): JsonResponse
    {
        [$actor, $policy] = $this->context($request);
        abort_unless($actor === $policy['manager'], 403);
        $data = $request->validate([
            'reference' => 'required|alpha_dash:ascii|max:80',
            'store_id' => 'required_without:branch|prohibits:branch|integer|exists:fixture_retail_stores,id',
            'branch' => 'required_without:store_id|array:name,location',
            ...$this->branchRules('branch.'),
            'vendor' => 'required|string|exists:fixture_retail_vendors,code',
            'vendor_pic' => 'nullable|string|max:180',
            'title' => 'nullable|string|max:180',
            'deadline' => 'required|date_format:Y-m-d',
            'support' => 'sometimes|array|list|max:10',
            'support.*' => 'required|string|max:16000',
            ...$this->peopleRules(),
        ]);
        $fingerprint = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($data, $actor, $fingerprint) {
            $this->reserveWrite();
            $existing = DB::table('fixture_retail_tasks')->where('creator', $actor)->where('reference', $data['reference'])->first();
            if ($existing !== null) {
                abort_unless($existing->fingerprint === $fingerprint, 409);

                return response()->json(['id' => $existing->id, 'store_id' => $existing->store_id]);
            }
            $this->validateDesigners($data['assignees']);
            $store = $data['store_id'] ?? $this->branch($data['branch'], $actor);
            $id = DB::table('fixture_retail_tasks')->insertGetId([
                'store_id' => $store, 'creator' => $actor, 'reference' => $data['reference'], 'fingerprint' => $fingerprint,
                'vendor' => $data['vendor'], 'vendor_pic' => $data['vendor_pic'] ?? null, 'title' => $data['title'] ?? null,
                'deadline' => $data['deadline'], 'created_at' => now(),
            ]);
            $this->replacePeople($id, 'assignees', $data['assignees']);
            $this->replacePeople($id, 'cc', $data['cc'] ?? []);
            $this->event($id, $actor, 'created', ['status' => 'pending', 'deadline' => $data['deadline']]);
            foreach ($data['support'] ?? [] as $index => $content) {
                $this->saveFile($id, $actor, 'support', $index + 1, $content);
            }

            return response()->json(['id' => $id, 'store_id' => $store], 201);
        });
    }

    public function tasks(Request $request): JsonResponse
    {
        [$actor, $policy] = $this->context($request);

        return response()->json($this->visibleTasks($actor, $policy)->orderBy('id')->paginate(50));
    }

    public function showTask(Request $request, int $task): JsonResponse
    {
        [$actor, $policy] = $this->context($request);
        $row = $this->readTask($task, $actor, $policy);
        $row->files = DB::table('fixture_retail_files')->where('task_id', $task)->orderBy('id')->get(['id', 'kind', 'version', 'created_at']);
        $row->history = DB::table('fixture_retail_events')->where('task_id', $task)->orderBy('id')->get()->map(function ($event) {
            $event->details = json_decode($event->details, true, flags: JSON_THROW_ON_ERROR);

            return $event;
        });

        return response()->json($row);
    }

    public function people(Request $request, int $task): Response
    {
        [$actor, $policy] = $this->context($request);
        abort_unless($actor === $policy['manager'], 403);
        $rules = $this->peopleRules();
        $rules['assignees'] = 'sometimes|array|list|min:1|max:50';
        $data = $request->validate($rules);
        abort_if($data === [], 422);
        DB::transaction(function () use ($data, $task, $actor) {
            $this->reserveWrite();
            abort_unless(DB::table('fixture_retail_tasks')->where('id', $task)->exists(), 404);
            foreach ($data as $kind => $ids) {
                if ($kind === 'assignees') {
                    $this->validateDesigners($ids);
                }
                $this->replacePeople($task, $kind, $ids);
            }
            $this->event($task, $actor, 'people_changed', $data);
        });

        return response()->noContent();
    }

    public function upload(Request $request, int $task): JsonResponse
    {
        [$actor, $policy] = $this->context($request);
        $data = $request->validate(['kind' => 'required|in:support,draft,design', 'content' => 'required|string|max:16000']);

        return DB::transaction(function () use ($task, $actor, $policy, $data) {
            $this->reserveWrite();
            $row = $this->readTask($task, $actor, $policy);
            $kind = $data['kind'];
            abort_unless($kind === 'support' ? $actor === $policy['manager'] : $this->assigned($task, $actor), 403);
            abort_if(in_array($row->status, ['sent', 'cancelled'], true), 409);
            abort_if($kind === 'draft' && $row->status !== 'pending', 409);
            abort_if($kind === 'design' && ! in_array($row->status, ['designing', 'design_approved'], true), 409);
            $version = 1 + DB::table('fixture_retail_files')->where('task_id', $task)->where('kind', $kind)->max('version');
            $id = $this->saveFile($task, $actor, $kind, $version, $data['content']);

            return response()->json(['id' => $id, 'version' => $version], 201);
        });
    }

    private function saveFile(int $task, int $actor, string $kind, int $version, string $content): int
    {
        $id = DB::table('fixture_retail_files')->insertGetId(['kind' => $kind, 'content' => $content,
            'task_id' => $task, 'uploader' => $actor, 'version' => $version, 'created_at' => now()]);
        $this->event($task, $actor, 'file_uploaded', ['id' => $id, 'kind' => $kind, 'version' => $version]);

        return $id;
    }

    public function file(Request $request, int $task, int $file): JsonResponse
    {
        [$actor, $policy] = $this->context($request);
        $this->readTask($task, $actor, $policy);
        $row = DB::table('fixture_retail_files')->where('task_id', $task)->find($file);
        abort_if($row === null, 404);

        return response()->json($row)->header('Cache-Control', 'private, no-store');
    }

    public function status(Request $request, int $task): JsonResponse
    {
        [$actor, $policy] = $this->context($request);
        abort_unless($actor === ($policy['leader'] ?? null), 403);
        $data = $request->validate([
            'status' => 'required|in:pending,draft_approved,designing,design_approved,sent,cancelled',
            'file_id' => 'required_if:status,draft_approved,design_approved,sent|integer',
            'occurred_at' => 'required_if:status,draft_approved,design_approved,sent|date_format:Y-m-d H:i:s',
            'note' => 'required_if:status,pending,cancelled|nullable|string|max:1000',
        ]);
        $next = $data['status'];

        return DB::transaction(function () use ($task, $actor, $policy, $data, $next) {
            $this->reserveWrite();
            $row = $this->readTask($task, $actor, $policy);
            $allowed = match ($row->status) {
                'pending' => ['draft_approved', 'cancelled'],
                'draft_approved' => ['pending', 'designing', 'cancelled'],
                'designing' => ['design_approved', 'cancelled'],
                'design_approved' => ['designing', 'design_approved', 'sent', 'cancelled'],
                default => [],
            };
            abort_unless(in_array($next, $allowed, true), 409);
            if ($row->status === 'design_approved' && $next === 'designing') {
                abort_unless(filled($data['note'] ?? null), 422);
            }
            $details = ['from' => $row->status, 'to' => $next, 'note' => $data['note'] ?? null];
            $changes = ['status' => $next];
            if (in_array($next, ['draft_approved', 'design_approved', 'sent'], true)) {
                $kind = $next === 'draft_approved' ? 'draft' : 'design';
                $file = DB::table('fixture_retail_files')->where('task_id', $task)->where('kind', $kind)->orderByDesc('version')->first();
                abort_unless($file !== null && $file->id === (int) $data['file_id'], 409);
                abort_if($data['occurred_at'] < $file->created_at || $data['occurred_at'] > now()->toDateTimeString(), 422);
                $details += ['file_id' => $file->id, 'occurred_at' => $data['occurred_at'], 'source' => $next === 'sent' ? 'external_email' : 'external_ceo'];
                if ($next === 'sent') {
                    $approval = DB::table('fixture_retail_events')->where('task_id', $task)->where('type', 'external_design_approval')->latest('id')->value('details');
                    $approval = $approval === null ? [] : json_decode($approval, true, flags: JSON_THROW_ON_ERROR);
                    abort_unless(($approval['file_id'] ?? null) === $file->id && $data['occurred_at'] >= $approval['occurred_at'], 409);
                    $changes['sent_at'] = $data['occurred_at'];
                }
            }
            DB::table('fixture_retail_tasks')->where('id', $task)->update($changes);
            $this->event($task, $actor, $next === 'design_approved' ? 'external_design_approval' : 'status', $details);

            return response()->json($changes);
        });
    }

    public function deadline(Request $request, int $task): JsonResponse
    {
        [$actor, $policy] = $this->context($request);
        abort_unless($actor === ($policy['leader'] ?? null), 403);
        $data = $request->validate(['deadline' => 'required|date_format:Y-m-d', 'note' => 'required|string|max:1000']);

        return DB::transaction(function () use ($task, $actor, $policy, $data) {
            $this->reserveWrite();
            $row = $this->readTask($task, $actor, $policy);
            abort_if(in_array($row->status, ['sent', 'cancelled'], true), 409);
            if ($row->deadline !== $data['deadline']) {
                DB::table('fixture_retail_tasks')->where('id', $task)->update(['deadline' => $data['deadline']]);
                $this->event($task, $actor, 'deadline_changed', ['previous' => $row->deadline, 'current' => $data['deadline'], 'note' => $data['note']]);
            }

            return response()->json(['deadline' => $data['deadline']]);
        });
    }

    public function performance(Request $request): JsonResponse
    {
        [$actor, $policy] = $this->context($request);
        $this->scope($actor, $policy, 'report');
        abort_if($request->hasAny(['compare', 'attention_threshold']), 422);
        $period = $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from']);
        $tasks = DB::table('fixture_retail_tasks')->whereBetween('created_at', [$period['from'].' 00:00:00', $period['to'].' 23:59:59'])->get();
        $total = $tasks->count();
        $statuses = $tasks->countBy('status');
        $today = now()->toDateString();
        $result = ['total' => $total, 'statuses' => (object) $statuses->all(), 'cancelled' => $statuses->get('cancelled', 0),
            'on_time' => 0, 'sent_late' => 0, 'open_overdue' => 0, 'no_deadline' => 0];
        $durations = [];
        foreach ($tasks as $task) {
            if ($task->status === 'cancelled') {
                continue;
            }
            if ($task->sent_at !== null) {
                $durations[] = (int) Carbon::parse($task->created_at)->diffInSeconds($task->sent_at);
            }
            if ($task->deadline === null) {
                $result['no_deadline']++;
            } elseif ($task->sent_at !== null) {
                $result[substr($task->sent_at, 0, 10) <= $task->deadline ? 'on_time' : 'sent_late']++;
            } elseif ($task->deadline < $today) {
                $result['open_overdue']++;
            }
        }
        $terminal = ['sent', 'cancelled'];
        $queue = $tasks->whereNotIn('status', $terminal)->groupBy('status')->map(fn ($rows) => $rows->pluck('id')->values());

        return response()->json($result + ['period' => $period, 'average_completion_seconds' => $durations === [] ? null : array_sum($durations) / count($durations),
            'completion_ratio' => $total === 0 ? null : $statuses->get('sent', 0) / $total, 'active_queue' => (object) $queue->all()]);
    }

    private function visibleTasks(int $actor, array $policy): Builder
    {
        $query = DB::table('fixture_retail_tasks')->select(['id', 'store_id', 'title', 'vendor', 'vendor_pic', 'deadline', 'status', 'sent_at', 'created_at']);
        if ($actor !== $policy['manager'] && $actor !== ($policy['leader'] ?? null)) {
            $query->where(function (Builder $scope) use ($actor) {
                $scope->whereIn('id', DB::table('fixture_retail_assignees')->where('user_id', $actor)->select('task_id'))
                    ->orWhereIn('id', DB::table('fixture_retail_cc')->where('user_id', $actor)->select('task_id'));
            });
        }

        return $query;
    }

    private function readTask(int $task, int $actor, array $policy): stdClass
    {
        $row = $this->visibleTasks($actor, $policy)->find($task);
        abort_if($row === null, 403);

        return $row;
    }

    private function assigned(int $task, int $actor): bool
    {
        return DB::table('fixture_retail_assignees')->where('task_id', $task)->where('user_id', $actor)->exists();
    }

    private function reserveWrite(): void
    {
        // Begin with a write statement so subsequent reads run under SQLite's writer reservation.
        DB::table('fixture_retail_stores')->whereRaw('1 = 0')->update(['identity' => '']);
    }

    private function branchRules(string $prefix = ''): array
    {
        $presence = $prefix === '' ? 'required' : 'required_with:branch';

        return [$prefix.'name' => "$presence|string|max:150", $prefix.'location' => "$presence|string|max:250"];
    }

    private function branch(array $branch, int $actor): int
    {
        $identity = $this->identity($branch);
        $stores = DB::table('fixture_retail_stores');
        $existing = (clone $stores)->where('identity', $identity)->value('id');
        if ($existing !== null) {
            return $existing;
        }
        abort_if($stores->get(['name'])->contains(fn ($row) => RetailBranchIdentity::normalize($row->name) === RetailBranchIdentity::normalize($branch['name'])), 409, 'Select an existing branch or resolve the identity outside automatic matching.');

        $id = $stores->insertGetId($branch + ['identity' => $identity]);
        $this->brandingEvent($id, null, $actor, ['created' => $branch]);

        return $id;
    }

    private function identity(array $branch): string
    {
        return RetailBranchIdentity::fingerprint($branch['name'], $branch['location']);
    }

    private function peopleRules(): array
    {
        return [
            'assignees' => 'required|array|list|min:1|max:50',
            'assignees.*' => 'required|integer|distinct|exists:users,id',
            'cc' => 'sometimes|array|list|max:50',
            'cc.*' => 'required|integer|distinct|exists:users,id',
        ];
    }

    private function validateDesigners(array $ids): void
    {
        abort_unless(DB::table('user_roles')->whereIn('user_id', $ids)->where('role', 'creative_designer')->where('access_enabled', true)->count() === count($ids), 422);
    }

    private function replacePeople(int $task, string $kind, array $ids): void
    {
        $rows = DB::table('fixture_retail_'.$kind);
        (clone $rows)->where('task_id', $task)->delete();
        $rows->insert(array_map(fn ($id) => ['task_id' => $task, 'user_id' => $id], $ids));
    }

    private function event(int $task, int $actor, string $type, array $details): void
    {
        DB::table('fixture_retail_events')->insert([
            'task_id' => $task, 'actor' => $actor, 'type' => $type,
            'details' => json_encode($details, JSON_THROW_ON_ERROR), 'recorded_at' => now(),
        ]);
    }

    private function context(Request $request): array
    {
        $policy = config('app.retail_fixture');
        abort_unless(app()->environment('testing') && DB::connection()->getDriverName() === 'sqlite'
            && DB::connection()->getDatabaseName() === ':memory:' && is_int($policy['manager'] ?? null), 404);
        [$id, , $provider] = $this->principal->resolve($request);
        abort_unless($provider === 'doran', 403);

        return [$id, $policy];
    }
}
