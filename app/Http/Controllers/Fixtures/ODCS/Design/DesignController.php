<?php

namespace App\Http\Controllers\Fixtures\ODCS\Design;

use App\Http\Controllers\Controller;
use App\Services\Design\DesignCapacity;
use App\Services\Fixtures\PortalPrincipal;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class DesignController extends Controller
{
    public function __construct(private PortalPrincipal $principal, private DesignCapacity $calendar) {}

    public function store(Request $request): JsonResponse
    {
        [$actor, , $source] = $this->principal->resolve($request);
        abort_unless($source === 'doran', 403);
        $input = $request->validate([
            'key' => 'required|string|max:64',
            'designer_id' => 'required|integer|min:1',
            'category' => 'required|string|max:64',
            'title' => 'required|string|max:120',
            'brief' => 'required|string|max:4000',
            'mode' => 'required|in:auto,manual',
            'date' => 'required_if:mode,manual|prohibited_if:mode,auto|date_format:Y-m-d',
        ]);
        $designer = (int) $input['designer_id'];
        abort_if($designer === $actor, 422);
        $hash = hash('sha256', json_encode([$designer, $input['category'], $input['title'], $input['brief'], $input['mode'], $input['date'] ?? null], JSON_THROW_ON_ERROR));

        return $this->atomic(function () use ($actor, $input, $designer, $hash): JsonResponse {
            abort_unless($this->activeAccount($actor), 403);
            $previous = DB::table('fixture_design_requests')->where('requester_id', $actor)->where('submit_key', $input['key'])->first();
            if ($previous !== null) {
                abort_unless(hash_equals($previous->payload_hash, $hash), 409);

                return $this->result($previous);
            }

            abort_if(DB::table('fixture_design_requests')->where('requester_id', $actor)->where('status', 'done')
                ->whereNull('replacement_id')->whereNull('rating')->exists(), 409);
            $policy = $this->policy($input['category'], $designer);
            $slots = $this->project($designer, $policy, null);
            $target = $this->target($slots, $input['date'] ?? null, $designer);
            $id = DB::table('fixture_design_requests')->insertGetId([
                'requester_id' => $actor,
                'designer_id' => $designer,
                'submit_key' => $input['key'],
                'payload_hash' => $hash,
                'category' => $input['category'],
                'title' => $input['title'],
                'brief' => $input['brief'],
                'mode' => $input['mode'],
                'requested_date' => $input['date'] ?? null,
                'target_date' => $target,
                'minutes' => $policy['minutes'],
                'quadrant' => $policy['quadrant'],
                'status' => 'pending',
                'submitted_at' => now(),
            ]);

            return $this->result($this->find($id), 201);
        });
    }

    public function accept(Request $request, int $design): JsonResponse
    {
        [$actor, $role, $source] = $this->principal->resolve($request);
        abort_unless($source === 'doran' && $role === 'creative_designer', 403);

        return $this->atomic(function () use ($actor, $design): JsonResponse {
            abort_unless($this->activeAccount($actor, 'creative_designer'), 403);
            $row = $this->find($design);
            abort_unless((int) $row->designer_id === $actor, 404);
            if ($row->status === 'queued') {
                return $this->result($row);
            }
            abort_unless($row->status === 'pending', 409);
            abort_unless($this->activeAccount((int) $row->requester_id), 409);
            $policy = $this->policy($row->category, $actor);
            $slots = $this->project($actor, $policy, $design);
            $target = $this->target($slots, $row->requested_date, $actor);
            $chat = DB::table('fixture_conversations')->insertGetId([]);
            DB::table('fixture_conversation_members')->insert([
                ['conversation_id' => $chat, 'user_id' => $actor],
                ['conversation_id' => $chat, 'user_id' => $row->requester_id],
            ]);
            DB::table('fixture_design_allocations')->insert(array_map(
                static fn (string $day, int $minutes): array => ['request_id' => $design, 'work_date' => $day, 'minutes' => $minutes],
                array_keys($slots), array_values($slots),
            ));
            DB::table('fixture_design_requests')->where('id', $design)->update([
                'status' => 'queued',
                'target_date' => $target,
                'minutes' => $policy['minutes'],
                'quadrant' => $policy['quadrant'],
                'revision_limit' => $policy['revisions'],
                'conversation_id' => $chat,
                'accepted_at' => now(),
            ]);

            return $this->result($this->find($design));
        });
    }

    public function execute(Request $request, int $design, string $action = 'show'): JsonResponse
    {
        $policy = config('app.design_fixture.execution');
        abort_unless(is_array($policy) && is_array($policy['reviewers'] ?? null), 404);
        [$actor, , $source] = $this->principal->resolve($request);
        abort_unless($source === 'doran', 403);

        return $this->atomic(function () use ($request, $design, $action, $actor, $policy): JsonResponse {
            $row = $this->find($design);
            $reviewer = in_array($actor, $policy['reviewers'], true);
            abort_unless($this->activeAccount($actor), 403);
            abort_unless($reviewer || $actor === (int) $row->designer_id || $actor === (int) $row->requester_id, 404);

            return match ($action) {
                'show' => $this->showWork($row, $reviewer || $actor === (int) $row->designer_id),
                'start' => $this->start($row, $actor),
                'versions' => $this->submitVersion($request, $row, $actor),
                'review-internal' => $this->reviewVersion($request, $row, $actor, 'internal', $reviewer),
                'review-orderer' => $this->reviewVersion($request, $row, $actor, 'orderer', $actor === (int) $row->requester_id),
                'propose-replacement', 'decide-replacement' => $this->replaceWork($request, $row, $actor, $action, $reviewer),
                'handoff-mode', 'handoff', 'rating' => $this->closeWork($request, $row, $actor, $action),
                'reassign' => $this->reassign($request, $row, $actor, $reviewer),
                default => abort(404),
            };
        });
    }

    private function showWork(object $row, bool $internal): JsonResponse
    {
        $query = DB::table('fixture_design_versions as versions')->where('versions.request_id', $row->id);
        if (! $internal) {
            $query->join('fixture_design_reviews as reviews', 'reviews.version_id', '=', 'versions.id')
                ->where('reviews.stage', 'internal')->where('reviews.decision', 'approve');
        }
        $version = $query->latest('versions.number')->first(['versions.id', 'versions.number', 'versions.output']);

        return $this->executionResult($row->id, ['output' => $version === null ? null : [
            'version_id' => $version->id, 'number' => $version->number, 'text' => $version->output,
        ]]);
    }

    private function start(object $row, int $actor): JsonResponse
    {
        $this->requireDesigner($row, $actor);
        abort_unless(in_array($row->status, ['queued', 'internal_revision', 'minor_revision', 'paused'], true), 409);
        abort_if(DB::table('fixture_design_requests')->where('designer_id', $actor)->where('status', 'working')->exists(), 409);
        $this->transition($row, $actor, 'working', 'started', [], [
            'sla_due_at' => $row->sla_due_at ?? now()->addMinutes($row->minutes),
        ]);

        return $this->executionResult($row->id);
    }

    private function submitVersion(Request $request, object $row, int $actor): JsonResponse
    {
        $this->requireDesigner($row, $actor);
        abort_unless($row->status === 'working', 409);
        $input = $request->validate(['output' => 'required|string|max:4000']);
        $number = 1 + DB::table('fixture_design_versions')->where('request_id', $row->id)->max('number');
        $id = DB::table('fixture_design_versions')->insertGetId([
            'request_id' => $row->id, 'number' => $number, 'author_id' => $actor,
            'output' => $input['output'], 'submitted_at' => now(),
        ]);
        $this->transition($row, $actor, 'internal_review', 'version_submitted', ['version_id' => $id]);

        return $this->executionResult($row->id, ['version_id' => $id], 201);
    }

    private function reviewVersion(Request $request, object $row, int $actor, string $stage, bool $allowed): JsonResponse
    {
        abort_unless($allowed, 403);
        $input = $request->validate([
            'version_id' => 'required|integer|min:1',
            'decision' => 'required|in:approve,revise',
            'reason' => 'required_if:decision,revise|nullable|string|max:4000',
            'kind' => $stage === 'orderer' ? 'required_if:decision,revise|in:minor,major' : 'prohibited',
        ]);
        $versions = DB::table('fixture_design_versions')->where('request_id', $row->id);
        $id = (int) $input['version_id'];
        abort_unless((clone $versions)->where('id', $id)->exists(), 404);
        abort_unless($row->status === $stage.'_review' && $id === (int) $versions->max('id'), 409);
        abort_if(DB::table('fixture_design_reviews')->where(['version_id' => $id, 'stage' => $stage])->exists(), 409);
        DB::table('fixture_design_reviews')->insert([
            'version_id' => $id, 'stage' => $stage, 'actor_id' => $actor,
            'decision' => $input['decision'], 'reason' => $input['reason'] ?? null, 'decided_at' => now(),
        ]);
        $details = ['version_id' => $id, 'decision' => $input['decision']];
        if ($stage === 'internal' && $input['decision'] === 'approve') {
            $this->transition($row, $actor, 'orderer_review', 'delivered_for_review', $details,
                $row->first_delivered_at === null ? ['first_delivered_at' => now(), 'first_version_id' => $id] : []);
        } elseif ($stage === 'internal') {
            $this->transition($row, $actor, 'internal_revision', 'internal_revision', $details);
            $active = DB::table('fixture_design_requests')->where('designer_id', $row->designer_id)->where('status', 'working')->first();
            if ($active !== null) {
                $this->transition($active, $actor, 'paused', 'paused_for_revision', ['trigger_task_id' => $row->id, 'version_id' => $id, 'sla_due_at' => $active->sla_due_at]);
            }
        } elseif ($input['decision'] === 'approve') {
            $this->transition($row, $actor, 'handoff', 'orderer_approved', $details);
        } elseif ($input['kind'] === 'minor' && $row->minor_used < $row->revision_limit) {
            $this->transition($row, $actor, 'minor_revision', 'minor_revision', $details, ['minor_used' => $row->minor_used + 1]);
        } else {
            $this->transition($row, $actor, 'replacement_needed', 'replacement_needed', $details + ['cause' => $input['kind'] === 'major' ? 'scope' : 'quota']);
        }

        return $this->executionResult($row->id);
    }

    private function replaceWork(Request $request, object $row, int $actor, string $action, bool $reviewer): JsonResponse
    {
        if ($action === 'propose-replacement') {
            $this->requireDesigner($row, $actor);
            abort_unless($row->status === 'replacement_needed', 409);
            $input = $request->validate(['brief' => 'required|string|max:4000']);
            $this->transition($row, $actor, 'replacement_review', 'replacement_proposed', $input);
        } else {
            abort_unless($reviewer, 403);
            abort_unless($row->status === 'replacement_review', 409);
            $input = $request->validate(['decision' => 'required|in:approve,reject', 'reason' => 'required_if:decision,reject|nullable|string|max:4000']);
            if ($input['decision'] === 'reject') {
                $this->transition($row, $actor, 'replacement_needed', 'replacement_rejected', ['reason' => $input['reason']]);
            } else {
                $proposal = DB::table('fixture_design_events')->where('request_id', $row->id)->where('event', 'replacement_proposed')->latest('id')->value('details');
                $brief = json_decode($proposal, true, 512, JSON_THROW_ON_ERROR)['brief'];
                abort_unless($this->activeAccount((int) $row->requester_id), 409);
                $policy = $this->policy($row->category, $row->designer_id);
                $slots = $this->project($row->designer_id, $policy, null);
                $replacement = DB::table('fixture_design_requests')->insertGetId([
                    'requester_id' => $row->requester_id, 'designer_id' => $row->designer_id, 'category' => $row->category,
                    'submit_key' => '#replacement:'.Str::uuid(), 'payload_hash' => hash('sha256', $brief),
                    'title' => $row->title, 'brief' => $brief, 'mode' => 'auto', 'target_date' => array_key_last($slots),
                    'minutes' => $policy['minutes'], 'quadrant' => $policy['quadrant'], 'status' => 'pending', 'submitted_at' => now(),
                ]);
                $this->transition($row, $actor, 'done', 'replacement_approved', ['replacement_id' => $replacement], ['replacement_id' => $replacement]);
            }
        }

        return $this->executionResult($row->id);
    }

    private function closeWork(Request $request, object $row, int $actor, string $action): JsonResponse
    {
        if ($action === 'handoff') {
            $this->requireDesigner($row, $actor);
            abort_unless($row->status === 'softfile_handoff', 409);
            $input = $request->validate(['version_id' => 'required|integer|min:1']);
            $latest = DB::table('fixture_design_versions')->where('request_id', $row->id)->max('id');
            abort_unless((int) $input['version_id'] === (int) $latest, 409);
            $this->transition($row, $actor, 'done', 'handoff_verified', ['version_id' => $latest]);
        } else {
            abort_unless($actor === (int) $row->requester_id, 403);
            if ($action === 'handoff-mode') {
                abort_unless($row->status === 'handoff', 409);
                $request->validate(['mode' => 'required|in:softfile']);
                $this->transition($row, $actor, 'softfile_handoff', 'softfile_selected');
            } else {
                abort_unless($row->status === 'done' && $row->rating === null && $row->replacement_id === null, 409);
                $input = $request->validate(['stars' => 'required|integer|between:1,5']);
                $this->transition($row, $actor, 'done', 'rated', [], ['rating' => $input['stars']]);
            }
        }

        return $this->executionResult($row->id);
    }

    private function reassign(Request $request, object $row, int $actor, bool $allowed): JsonResponse
    {
        abort_unless($allowed, 403);
        abort_unless(in_array($row->status, ['queued', 'working'], true) && $row->first_delivered_at === null, 409);
        abort_if(DB::table('fixture_design_versions')->where('request_id', $row->id)->exists(), 409);
        $input = $request->validate(['designer_id' => 'required|integer|min:1', 'reason' => 'required|in:leave,illness']);
        $designer = (int) $input['designer_id'];
        abort_if(in_array($designer, [(int) $row->designer_id, (int) $row->requester_id], true), 422);
        $policy = $this->policy($row->category, $designer);
        $policy['minutes'] = (int) $row->minutes;
        $policy['quadrant'] = (int) $row->quadrant;
        $slots = $this->project($designer, $policy, $row->id);
        $target = $row->requested_date !== null
            ? $this->target($slots, $row->requested_date, $designer)
            : max($row->target_date, array_key_last($slots));
        $allocation = DB::table('fixture_design_allocations')->where('request_id', $row->id);
        $oldSlots = $allocation->orderBy('work_date')->pluck('minutes', 'work_date')->all();
        DB::table('fixture_design_allocations')->where('request_id', $row->id)->delete();
        foreach ($slots as $date => $minutes) {
            DB::table('fixture_design_allocations')->insert(['request_id' => $row->id, 'work_date' => $date, 'minutes' => $minutes]);
        }
        DB::table('fixture_conversation_members')->where('conversation_id', $row->conversation_id)->where('user_id', $row->designer_id)->delete();
        DB::table('fixture_conversation_members')->insert(['conversation_id' => $row->conversation_id, 'user_id' => $designer]);
        $this->transition($row, $actor, 'queued', 'reassigned', [
            'reason' => $input['reason'], 'old_designer_id' => $row->designer_id, 'new_designer_id' => $designer,
            'old_slots' => $oldSlots, 'new_slots' => $slots, 'old_target' => $row->target_date, 'new_target' => $target,
            'old_sla_due_at' => $row->sla_due_at,
        ], ['designer_id' => $designer, 'target_date' => $target, 'sla_due_at' => null]);

        return $this->executionResult($row->id);
    }

    private function requireDesigner(object $row, int $actor): void
    {
        abort_unless($actor === (int) $row->designer_id && $this->activeAccount($actor, 'creative_designer'), 403);
    }

    private function transition(object $row, int $actor, string $status, string $event, array $details = [], array $changes = []): void
    {
        DB::table('fixture_design_requests')->where('id', $row->id)->update(['status' => $status] + $changes);
        DB::table('fixture_design_events')->insert([
            'request_id' => $row->id, 'actor_id' => $actor, 'event' => $event,
            'details' => json_encode(['from' => $row->status, 'to' => $status] + $details, JSON_THROW_ON_ERROR),
            'occurred_at' => now(),
        ]);
    }

    private function executionResult(int $id, array $extra = [], int $status = 200): JsonResponse
    {
        $row = $this->find($id);
        $terminal = $row;
        while ($terminal->replacement_id !== null) {
            $terminal = $this->find($terminal->replacement_id);
        }

        return response()->json([
            'id' => $id, 'status' => $row->status, 'first_version_id' => $row->first_version_id, 'target_date' => $row->target_date,
            'sla_due_at' => $row->sla_due_at, 'first_delivered_at' => $row->first_delivered_at,
            'sla_met' => $row->first_delivered_at === null ? null : $row->first_delivered_at <= $row->sla_due_at,
            'minor_used' => $row->minor_used, 'rating' => $terminal->rating, 'replacement_id' => $row->replacement_id,
        ] + $extra, $status);
    }

    private function atomic(callable $operation): JsonResponse
    {
        abort_unless(DB::connection()->getDriverName() === 'sqlite' && is_array(config('app.design_fixture')), 404);

        return DB::transaction(function () use ($operation): JsonResponse {
            // Acquire SQLite's writer lock before reading the capacity or idempotency snapshot.
            DB::update('update fixture_design_requests set id = id where 0 = 1');

            return $operation();
        }, 3);
    }

    private function find(int $id): object
    {
        $row = DB::table('fixture_design_requests')->find($id);
        abort_if($row === null, 404);

        return $row;
    }

    private function result(object $row, int $status = 200): JsonResponse
    {
        return response()->json([
            'id' => $row->id,
            'status' => $row->status,
            'target_date' => $row->target_date,
            'conversation_id' => $row->conversation_id,
        ], $status);
    }

    private function activeAccount(int $id, ?string $role = null): bool
    {
        return DB::table('user_roles')->join('onboarding_states', 'onboarding_states.user_id', '=', 'user_roles.user_id')
            ->join('auth_identities', 'auth_identities.user_id', '=', 'user_roles.user_id')
            ->where('auth_identities.provider', 'doran')->where('user_roles.user_id', $id)->where('access_enabled', true)
            ->where('status', 'completed')->whereIn('role', $role === null ? PortalPrincipal::DORAN_ROLES : [$role])->exists();
    }

    private function policy(string $category, int $designer): array
    {
        $categories = config('app.design_fixture')['categories'] ?? [];
        $policy = $categories[$category] ?? null;
        if (! is_array($policy) || ! is_int($policy['minutes'] ?? null) || $policy['minutes'] < 1
            || ! in_array($policy['quadrant'] ?? null, [1, 2, 3, 4], true)
            || ! is_int($policy['revisions'] ?? null) || $policy['revisions'] < 0 || $policy['revisions'] > 255
            || ! is_array($policy['designers'] ?? null) || ! in_array($designer, $policy['designers'], true)
            || ! $this->activeAccount($designer, 'creative_designer')) {
            throw ValidationException::withMessages(['category' => 'No active fixture policy for this Designer and category.']);
        }

        return $policy;
    }

    private function project(int $designer, array $policy, ?int $requestId): array
    {
        $start = CarbonImmutable::today(config('app.timezone'));
        $booked = DB::table('fixture_design_allocations as slots')->join('fixture_design_requests as requests', 'requests.id', '=', 'slots.request_id')
            ->where('requests.designer_id', $designer)->where('slots.work_date', '>=', $start->toDateString())
            ->selectRaw('slots.work_date, sum(slots.minutes) as minutes')->groupBy('slots.work_date')->pluck('minutes', 'work_date')->all();

        $pending = DB::table('fixture_design_requests')->where('designer_id', $designer)->where('status', 'pending')
            ->where(function ($query) use ($policy, $requestId): void {
                $query->where('quadrant', '<', $policy['quadrant'])->orWhere(function ($same) use ($policy, $requestId): void {
                    $same->where('quadrant', $policy['quadrant']);
                    if ($requestId !== null) {
                        $same->where('id', '<', $requestId);
                    }
                });
            })->when($requestId !== null, fn ($query) => $query->where('id', '!=', $requestId))
            ->sum('minutes');
        $slots = $this->calendar->projectWorkSlots($start, fn (CarbonImmutable $day) => $this->capacity($day, $designer), $booked, (int) $pending, $policy['minutes']);
        if ($slots === []) {
            throw ValidationException::withMessages(['date' => 'No capacity in the fixture planning horizon.']);
        }

        return $slots;
    }

    private function capacity(CarbonImmutable $day, int $designer): int
    {
        $config = config('app.design_fixture');

        return $this->calendar->dayMinutes($day, $config['holidays'] ?? [], $config['unavailable'][$designer] ?? []);
    }

    private function target(array $slots, ?string $requested, int $designer): string
    {
        $earliest = array_key_last($slots);
        if ($requested !== null && ($requested < $earliest || $this->capacity(CarbonImmutable::parse($requested), $designer) === 0)) {
            throw ValidationException::withMessages(['date' => "Deadline is not feasible; earliest completion: $earliest."]);
        }

        return $requested ?? $earliest;
    }
}
