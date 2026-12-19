<?php

namespace App\Http\Controllers\Fixtures\ODCS\Video;

use App\Http\Controllers\Controller;
use App\Services\Fixtures\PortalPrincipal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use stdClass;

final class VideoController extends Controller
{
    public function __construct(private PortalPrincipal $principal) {}

    public function store(Request $request): JsonResponse
    {
        [$actor, $policy] = $this->context($request);
        abort_if($actor === $policy['manager'], 403);
        $data = $request->validate(['brief' => 'required|string|max:4000', 'public' => 'required|boolean', 'account' => 'nullable|alpha_dash:ascii|max:64']);
        $account = $data['account'] ?? null;
        abort_if($account !== null && (! $data['public'] || ! array_key_exists($account, $policy['accounts'] ?? [])), 422);

        return DB::transaction(function () use ($actor, $policy, $data, $account) {
            $id = DB::table('fixture_video_tasks')->insertGetId([
                'orderer' => $actor, 'manager' => $policy['manager'], 'account' => $account,
                'is_public' => $data['public'], 'publication' => $data['public'] ? 'pending' : 'not_applicable',
            ]);
            $this->version('briefs', $id, 1, $data['brief']);
            $this->event($id, $actor, 'created', ['version' => 1]);

            return response()->json(['id' => $id], 201);
        });
    }

    public function show(Request $request, int $video): JsonResponse
    {
        [$actor, $policy] = $this->context($request);
        $task = DB::table('fixture_video_tasks')->find($video);
        abort_if($task === null, 404);
        $manager = $actor === $task->manager && $actor === $policy['manager'];
        $crew = in_array($actor, [$task->scriptwriter, $task->shooter, $task->editor], true);
        $uploader = $actor === $task->uploader && $task->status === 'done';
        abort_unless($manager || $crew || $uploader || $actor === $task->orderer, 403);
        $showOutput = $manager || $actor === $task->editor || in_array($task->status, ['orderer_review', 'done'], true);

        return response()->json([
            'status' => $task->status,
            'publication' => $task->publication,
            'brief' => DB::table('fixture_video_briefs')->where('task_id', $video)->where('version', $task->brief_version)->first(['version', 'content']),
            'script' => $task->script,
            'output' => $showOutput ? DB::table('fixture_video_outputs')->where('task_id', $video)
                ->where('version', $task->output_version)->first(['version', 'content']) : null,
        ]);
    }

    public function execute(Request $request, int $video, string $action): JsonResponse
    {
        [$actor, $policy] = $this->context($request);
        $task = DB::table('fixture_video_tasks')->find($video);
        abort_if($task === null, 404);
        $manager = $actor === $task->manager && $actor === $policy['manager'];
        $orderer = $actor === $task->orderer;
        abort_unless(match ($action) {
            'brief', 'revise', 'handoff' => $orderer,
            'brief-acc' => $manager || $orderer,
            'assign', 'authorize', 'review', 'monitor' => $manager,
            'plan' => $actor === $task->scriptwriter,
            'shoot' => $actor === $task->shooter,
            'output' => $actor === $task->editor,
            'publish' => $orderer || $actor === $task->uploader,
        }, 403);

        return DB::transaction(function () use ($request, $task, $action, $actor, $manager, $policy) {
            // First statement is a conditional write: SQLite serializes writers before quota reads.
            $row = DB::table('fixture_video_tasks')->where('id', $task->id);
            abort_unless((clone $row)->where('revision', $task->revision)->increment('revision') === 1, 409);
            $change = $this->transition($request, $task, $action, $actor, $manager, $policy);
            if ($change !== []) {
                $row->update($change);
            }
            $state = $row->first(['status', 'brief_version', 'output_version', 'final_version', 'publication']);

            return response()->json($state);
        });
    }

    private function context(Request $request): array
    {
        $policy = config('app.video_fixture');
        abort_unless(DB::connection()->getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:'
            && is_int($policy['manager'] ?? null) && is_array($policy['crew'] ?? null), 404);
        [$id, , $provider] = $this->principal->resolve($request);
        abort_unless($provider === 'doran', 403);

        return [$id, $policy];
    }

    private function transition(Request $request, stdClass $task, string $action, int $actor, bool $manager, array $policy): array
    {
        $id = $task->id;
        $change = match ($action) {
            'brief' => $this->replaceBrief($request, $task),
            'brief-acc' => $this->approveBrief($request, $task, $actor, $manager ? 'manager' : 'orderer'),
            'assign' => $this->assign($request, $task, $policy),
            'plan' => $this->plan($request, $task),
            'authorize' => $this->authorizeProduction($task, $policy),
            'shoot' => $this->recordStep($request, $task, $actor, 'shoot', 'shooting', ['status' => 'editing'], 'reference'),
            'output' => $this->submitOutput($request, $task),
            'review', 'revise', 'handoff' => $this->reviewOutput($request, $task, $action, $actor),
            'publish' => $this->recordPublication($request, $task, $actor, 'publish', 'pending', 'uploaded', 'reference'),
            'monitor' => $this->recordPublication($request, $task, $actor, 'monitor', 'uploaded', 'monitored', 'note'),
        };
        if ($change !== [] && ! in_array($action, ['shoot', 'review', 'revise', 'publish', 'monitor'], true)) {
            $this->event($id, $actor, $action, $action === 'assign'
                ? ['before' => array_intersect_key((array) $task, $change), 'after' => $change]
                : $change);
        }

        return $change;
    }

    private function replaceBrief(Request $request, stdClass $task): array
    {
        $this->phase($task, 'brief');
        $brief = $request->validate(['brief' => 'required|string|max:4000'])['brief'];
        $next = $task->brief_version + 1;
        $this->version('briefs', $task->id, $next, $brief);

        return ['brief_version' => $next];
    }

    private function approveBrief(Request $request, stdClass $task, int $actor, string $side): array
    {
        $version = $this->currentVersion($request, $task->brief_version);
        $approvals = DB::table('fixture_video_brief_approvals')->where('task_id', $task->id)->where('version', $version);
        if ((clone $approvals)->where('side', $side)->exists()) {
            return [];
        }
        $this->phase($task, 'brief');
        DB::table('fixture_video_brief_approvals')->insert(['task_id' => $task->id, 'version' => $version, 'side' => $side, 'actor' => $actor, 'recorded_at' => now()]);

        return $approvals->count() === 2 ? ['status' => 'preproduction'] : [];
    }

    private function assign(Request $request, stdClass $task, array $policy): array
    {
        $this->phase($task, 'preproduction', 'waiting_allocation');
        $picRules = ['required', 'integer', 'exists:users,id'];
        $data = $request->validate([
            'scriptwriter' => $picRules, 'shooter' => $picRules, 'editor' => $picRules,
            'uploader' => $task->is_public ? $picRules : ['prohibited'], 'priority' => 'required|integer|min:1',
        ]);
        foreach (array_intersect_key($data, array_flip(['scriptwriter', 'shooter', 'editor', 'uploader'])) as $pic) {
            abort_unless(in_array((int) $pic, $policy['crew'], true), 422);
        }

        return $data;
    }

    private function plan(Request $request, stdClass $task): array
    {
        $this->phase($task, 'preproduction', 'waiting_allocation');

        return $request->validate([
            'script' => 'required|string|max:4000', 'shoot_on' => 'required|date_format:Y-m-d',
            'edit_on' => 'required|date_format:Y-m-d|after_or_equal:shoot_on',
            'finalize_on' => 'required|date_format:Y-m-d|after_or_equal:edit_on',
        ]);
    }

    private function authorizeProduction(stdClass $task, array $policy): array
    {
        if ($task->status === 'shooting') {
            return [];
        }
        $this->phase($task, 'preproduction', 'waiting_allocation');
        abort_if($task->finalize_on === null || $task->priority === null, 409);
        $period = null;
        if ($task->account !== null) {
            $month = substr($task->finalize_on, 0, 7);
            $account = $policy['accounts'][$task->account] ?? null;
            abort_unless(is_array($account) || $account === false, 409);
            if (is_array($account)) {
                $limit = $account[$month] ?? null;
                abort_unless(is_int($limit) && $limit >= 0, 409);
                DB::table('fixture_video_quota')->insertOrIgnore(['account' => $task->account, 'period' => $month]);
                $allocated = DB::table('fixture_video_quota')->where('account', $task->account)->where('period', $month)
                    ->where('allocated', '<', $limit)->increment('allocated');
                if ($allocated === 0) {
                    return $task->status === 'waiting_allocation' ? [] : ['status' => 'waiting_allocation'];
                }
                $period = $month;
            }
        }

        return ['status' => 'shooting', 'quota_period' => $period];
    }

    private function submitOutput(Request $request, stdClass $task): array
    {
        $this->phase($task, 'editing');
        $reference = $this->text($request, 'reference');
        $next = $task->output_version + 1;
        $this->version('outputs', $task->id, $next, $reference);

        return ['status' => 'manager_review', 'output_version' => $next];
    }

    private function reviewOutput(Request $request, stdClass $task, string $action, int $actor): array
    {
        $version = $this->currentVersion($request, $task->output_version);
        if ($action === 'review') {
            $data = $request->validate(['decision' => 'required|in:approve,revise', 'note' => 'required_if:decision,revise|nullable|string|max:4000']);
            $details = ['version' => $version] + $data;
            if (DB::table('fixture_video_events')->where('task_id', $task->id)->where('action', 'review')
                ->where('details->version', $version)->where('details->decision', $data['decision'])->exists()) {
                return [];
            }
            $this->phase($task, 'manager_review');
            $this->event($task->id, $actor, $action, $details);

            return ['status' => $data['decision'] === 'approve' ? 'orderer_review' : 'editing'];
        }
        if ($action === 'revise') {
            $this->phase($task, 'orderer_review');
            $this->event($task->id, $actor, $action, ['version' => $version, 'note' => $this->text($request, 'note')]);

            return ['status' => 'shooting'];
        }
        if ($task->status === 'done' && $task->final_version === $version) {
            return [];
        }
        $this->phase($task, 'orderer_review');
        if ($task->quota_period !== null) {
            $used = DB::table('fixture_video_quota')->where('account', $task->account)->where('period', $task->quota_period)
                ->whereColumn('used', '<', 'allocated')->increment('used');
            abort_unless($used === 1, 409);
        }

        return ['status' => 'done', 'final_version' => $version];
    }

    private function recordPublication(Request $request, stdClass $task, int $actor, string $action, string $before, string $after, string $field): array
    {
        $this->phase($task, 'done');
        abort_unless($task->is_public && $task->publication === $before, 409);

        return $this->recordStep($request, $task, $actor, $action, 'done', ['publication' => $after], $field);
    }

    private function recordStep(Request $request, stdClass $task, int $actor, string $action, string $phase, array $change, string $field): array
    {
        $this->phase($task, $phase);
        $this->event($task->id, $actor, $action, [$field => $this->text($request, $field), 'version' => $task->final_version]);

        return $change;
    }

    private function phase(stdClass $task, string ...$allowed): void
    {
        abort_unless(in_array($task->status, $allowed, true), 409);
    }

    private function currentVersion(Request $request, int $current): int
    {
        $version = (int) $request->validate(['version' => 'required|integer|min:1'])['version'];
        abort_unless($version === $current, 409);

        return $version;
    }

    private function text(Request $request, string $field): string
    {
        return $request->validate([$field => 'required|string|max:4000'])[$field];
    }

    private function version(string $kind, int $id, int $version, string $content): void
    {
        DB::table('fixture_video_'.$kind)->insert(['task_id' => $id, 'version' => $version, 'content' => $content]);
    }

    private function event(int $id, int $actor, string $action, array $details): void
    {
        DB::table('fixture_video_events')->insert(['task_id' => $id, 'actor' => $actor, 'action' => $action,
            'details' => json_encode($details, JSON_THROW_ON_ERROR), 'recorded_at' => now()]);
    }
}
