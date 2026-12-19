<?php

namespace App\Http\Controllers\Portal\ODCS\Photo;

use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalSession;
use App\Services\Production\SubmittedProductionRequests;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class PhotoMoodboardController
{
    private const CREW = ['creative_video', 'creative_video_analyst', 'content_creator'];

    public function __construct(private PortalSession $sessions, private PortalAccountAccess $accounts, private SubmittedProductionRequests $productionRequests) {}

    public function assign(Request $request, int $production): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $production): void {
            abort_unless($current['state'] === 'completed' && $current['role'] === 'manager', 403);
            $task = $this->productionRequests->find($production, 'photo', lock: true);
            abort_unless($task->status === 'photo_pending', 409);
            $assignee = $request->validate(['user_id' => ['required', 'integer', 'min:1']])['user_id'];
            abort_unless($this->accounts->activeAccounts()->where('users.id', $assignee)->whereIn('user_roles.role', self::CREW)->exists(), 422);
            DB::table('production_requests')->where('id', $production)->update(['moodboard_assignee_id' => $assignee]);
        });

        return response()->noContent();
    }

    public function index(Request $request, int $production): JsonResponse
    {
        $current = $this->sessions->current($request);
        abort_unless($current['state'] === 'completed', 403);
        $task = $this->productionRequests->find($production, 'photo');
        abort_unless($current['user']->id === $task->orderer_id || $current['role'] === 'manager' || $this->isAssignee($current, $task), 404);

        return response()->json($this->versions($production)->latest('version')->paginate(25, ['version', 'author_id', 'notes', 'decision', 'feedback', 'decided_at', 'created_at']));
    }

    public function store(Request $request, int $production): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $production): JsonResponse {
            abort_unless($current['state'] === 'completed', 403);
            $task = $this->productionRequests->find($production, 'photo', lock: true);
            abort_unless($this->isAssignee($current, $task), 403);
            $input = $request->validate(['key' => ['required', 'uuid'], 'notes' => ['required', 'string', 'max:8000']]);
            $versions = $this->versions($production);
            $actor = $current['user']->id;
            $key = strtolower($input['key']);
            $existing = (clone $versions)->where('action_key', $key)->first();
            if ($existing !== null) {
                abort_unless($existing->author_id === $actor && $existing->notes === $input['notes'], 409);

                return response()->json(['version' => $existing->version]);
            }
            $previous = (clone $versions)->latest('version')->first();
            abort_unless($task->status === 'photo_pending' && ($previous === null || $previous->decision === 'changes_requested'), 409);
            $version = ($previous?->version ?? 0) + 1;
            DB::table('production_photo_moodboards')->insert([
                'production_request_id' => $production, 'author_id' => $actor, 'action_key' => $key,
                'version' => $version, 'notes' => $input['notes'], 'created_at' => now(),
            ]);

            return response()->json(['version' => $version], 201);
        });
    }

    public function decide(Request $request, int $production, int $version): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $production, $version): JsonResponse {
            abort_unless($current['state'] === 'completed', 403);
            $task = $this->productionRequests->find($production, 'photo', lock: true);
            $actor = $current['user']->id;
            abort_unless($task->orderer_id === $actor, 404);
            $input = $request->validate([
                'decision' => ['required', 'in:approved,changes_requested'],
                'feedback' => ['required_if:decision,changes_requested', 'nullable', 'string', 'max:4000'],
            ]);
            $row = $this->versions($production)->latest('version')->first();
            abort_unless($row !== null && $row->version === $version, 409);
            $decision = $input['decision'];
            $feedback = $input['feedback'] ?? null;
            if ($row->decision !== null) {
                abort_unless($row->decision === $decision && $row->decided_by === $actor && $row->feedback === $feedback, 409);
            } else {
                abort_unless($task->status === 'photo_pending', 409);
                $this->versions($production)->where('id', $row->id)->update([
                    'decision' => $decision, 'feedback' => $feedback, 'decided_by' => $actor, 'decided_at' => now(),
                ]);
            }

            return response()->json(['version' => $version, 'decision' => $decision]);
        });
    }

    private function versions(int $production): Builder
    {
        return DB::table('production_photo_moodboards')->where('production_request_id', $production);
    }

    private function isAssignee(array $current, object $task): bool
    {
        return $task->moodboard_assignee_id === $current['user']->id && in_array($current['role'], self::CREW, true);
    }
}
