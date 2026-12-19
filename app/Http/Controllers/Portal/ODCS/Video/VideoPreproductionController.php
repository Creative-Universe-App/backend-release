<?php

namespace App\Http\Controllers\Portal\ODCS\Video;

use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalSession;
use App\Services\Production\SubmittedProductionRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class VideoPreproductionController
{
    private const STAGES = [
        'scriptwriter' => ['creative_video_analyst', 'content_creator'],
        'storyboard' => ['content_creator'],
        'shooting' => ['creative_video', 'content_creator'],
        'editor' => ['creative_video'],
    ];

    public function __construct(private PortalSession $sessions, private PortalAccountAccess $accounts, private SubmittedProductionRequests $productionRequests) {}

    public function assign(Request $request, int $production, string $stage): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $production, $stage): JsonResponse {
            abort_unless($current['state'] === 'completed' && $current['role'] === 'manager', 403);
            abort_unless(isset(self::STAGES[$stage]), 404);
            $task = $this->productionRequests->find($production, 'video', lock: true);
            $input = $request->validate(['version' => ['required', 'integer', 'min:1'], 'user_id' => ['required', 'integer'], 'reason' => ['required', 'string', 'max:1000']]);
            abort_unless($task->status === 'preproduction' && $task->approved_brief_version !== null && $task->brief_version === (int) $input['version'] && $task->approved_brief_version === (int) $input['version'], 409);
            $target = $this->accounts->activeAccounts()->where('users.id', $input['user_id'])->whereIn('user_roles.role', self::STAGES[$stage])->exists();
            abort_unless($target, 422);
            $previous = DB::table('video_assignment_events')->where('production_request_id', $production)->where('stage', $stage)->orderByDesc('id')->first();
            if ($previous?->user_id !== (int) $input['user_id'] || $previous->brief_version !== (int) $input['version']) {
                DB::table('video_assignment_events')->insert([
                    'production_request_id' => $production, 'stage' => $stage, 'previous_user_id' => $previous?->user_id,
                    'user_id' => $input['user_id'], 'actor_id' => $current['user']->id, 'brief_version' => $input['version'],
                    'reason' => $input['reason'], 'created_at' => now(),
                ]);
            }

            return response()->json(['user_id' => (int) $input['user_id'], 'approved_brief_version' => $task->approved_brief_version]);
        });
    }

    public function save(Request $request, int $production): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $production): JsonResponse {
            abort_unless($current['state'] === 'completed' && in_array($current['role'], ['creative_video_analyst', 'content_creator'], true), 403);
            $task = DB::table('production_requests')->where('id', $production)->where('kind', 'video')->lockForUpdate()->first();
            abort_if($task === null, 404);
            $assignment = DB::table('video_assignment_events')->where('production_request_id', $production)->where('stage', 'scriptwriter')->orderByDesc('id')->first();
            abort_unless($assignment?->user_id === $current['user']->id, 403);
            $input = $request->validate([
                'version' => ['required', 'integer', 'min:1'],
                'storyline' => ['required', 'string', 'max:10000'], 'dialogue' => ['required', 'string', 'max:10000'],
                'tone' => ['required', 'string', 'max:1000'], 'message' => ['required', 'string', 'max:4000'],
                'target_script' => ['required', 'date_format:Y-m-d'], 'target_editing' => ['required', 'date_format:Y-m-d'],
                'target_final' => ['required', 'date_format:Y-m-d'],
            ]);
            abort_unless($task->status === 'preproduction' && $task->approved_brief_version !== null && $task->brief_version === (int) $input['version'] && $task->approved_brief_version === (int) $input['version'], 409);
            $version = $input['version'];
            unset($input['version']);
            DB::table('video_preproduction_versions')->insert([
                'production_request_id' => $production, 'brief_version' => $version, 'author_id' => $current['user']->id,
                'material' => json_encode($input, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);

            return response()->json(['material' => $input]);
        });
    }

    public function show(Request $request, int $production): JsonResponse
    {
        $current = $this->sessions->current($request);
        abort_unless($current['state'] === 'completed', 403);
        $task = DB::table('production_requests')->where('id', $production)->where('kind', 'video')->first();
        abort_if($task === null, 404);
        $assignments = DB::table('video_assignment_events')->where('production_request_id', $production)
            ->where('brief_version', $task->approved_brief_version)->latest('id')->get(['stage', 'user_id'])->unique('stage')->pluck('user_id', 'stage');
        $assigned = $assignments->contains(fn (int $user, string $stage): bool => $user === $current['user']->id && in_array($current['role'], self::STAGES[$stage], true));
        abort_unless(($current['role'] === 'manager' && $task->submitted_at !== null) || $task->orderer_id === $current['user']->id || $assigned, 404);

        $material = DB::table('video_preproduction_versions')->where('production_request_id', $production)
            ->where('brief_version', $task->approved_brief_version)->latest('id')->value('material');
        $priority = DB::table('video_priority_events')->where('production_request_id', $production)
            ->where('brief_version', $task->approved_brief_version)->latest('id')->value('priority');

        return response()->json(['approved_brief_version' => $task->approved_brief_version, 'scriptwriter_id' => $assignments->get('scriptwriter'), 'assignments' => (object) $assignments->all(), 'priority' => $priority,
            'material' => $material === null ? null : json_decode($material, true, 512, JSON_THROW_ON_ERROR)]);
    }

    public function priority(Request $request, int $production): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $production): JsonResponse {
            abort_unless($current['state'] === 'completed' && $current['role'] === 'manager', 403);
            $task = DB::table('production_requests')->where('id', $production)->where('kind', 'video')->lockForUpdate()->first();
            abort_if($task === null, 404);
            $input = $request->validate(['version' => ['required', 'integer', 'min:1'], 'priority' => ['required', 'integer', 'min:1', 'max:2147483647'], 'reason' => ['required', 'string', 'max:1000']]);
            $version = (int) $input['version'];
            abort_unless($task->status === 'preproduction' && $task->brief_version === $version && $task->approved_brief_version === $version, 409);
            $key = ['production_request_id' => $production, 'brief_version' => $version];
            $priority = (int) $input['priority'];
            $previous = DB::table('video_priority_events')->where($key)->latest('id')->value('priority');
            if ($previous !== $priority) {
                DB::table('video_priority_events')->insert($key + ['priority' => $priority, 'actor_id' => $current['user']->id, 'reason' => $input['reason'], 'created_at' => now()]);
            }

            return response()->json(['priority' => $priority]);
        });
    }
}
