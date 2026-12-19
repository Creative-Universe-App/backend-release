<?php

namespace App\Http\Controllers\Portal\ODCS\Production;

use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalSession;
use App\Services\Production\ProductionIntake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class ProductionRequestController
{
    public function __construct(private PortalSession $sessions, private ProductionIntake $intake) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $this->sessions->currentActor($request);
        $kind = $request->validate(['kind' => ['sometimes', 'required', 'in:video,photo']])['kind'] ?? null;

        $tasks = $this->intake->paginate($actor, $kind);

        return response()->json($tasks->through(function (object $task): object {
            $task->title = json_decode($task->details, true, flags: JSON_THROW_ON_ERROR)['title'] ?? null;
            unset($task->details);

            return $task;
        }));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request): JsonResponse {
            [$task, $created] = $this->intake->store(
                $actor,
                fn () => $request->validate([
                    'key' => ['required', 'uuid'], 'kind' => ['required', 'in:video,photo'], 'details' => ['present', 'array'],
                ]),
                $this->validateDetails(...),
            );

            return $this->result($task, $created ? 201 : 200, lock: true);
        });
    }

    public function show(Request $request, int $production): JsonResponse
    {
        return $this->result($this->intake->task($this->sessions->currentActor($request), $production));
    }

    public function history(Request $request, int $production): JsonResponse
    {
        $task = $this->intake->task($this->sessions->currentActor($request), $production);
        $approvals = DB::table('production_brief_approvals')->where('production_request_id', $task->id)
            ->orderBy('approved_at')->get(['version', 'side', 'actor_id', 'approved_at'])->groupBy('version');
        $briefs = DB::table('production_request_briefs')->where('production_request_id', $task->id)
            ->orderByDesc('version')->paginate(25, ['version', 'author_id', 'details', 'created_at']);

        return response()->json($briefs->through(fn (object $brief) => [
            'version' => $brief->version, 'author_id' => $brief->author_id, 'created_at' => $brief->created_at,
            'details' => json_decode($brief->details, true, flags: JSON_THROW_ON_ERROR),
            'approvals' => $approvals->get($brief->version, []),
        ]));
    }

    public function updateBrief(Request $request, int $production): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request, $production): JsonResponse {
            $task = $this->intake->updateBrief(
                $actor,
                $production,
                fn () => $request->validate(['version' => ['required', 'integer', 'min:1'], 'details' => ['present', 'array']]),
                $this->validateDetails(...),
            );

            return $this->result($task, lock: true);
        });
    }

    public function submit(Request $request, int $production): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request, $production): JsonResponse {
            $task = $this->intake->submit($actor, $production, fn () => $this->version($request), $this->validateDetails(...));

            return $this->result($task, lock: true);
        });
    }

    public function approveVideoBrief(Request $request, int $production): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request, $production): JsonResponse {
            $task = $this->intake->approveVideoBrief($actor, $production, fn () => $this->version($request));

            return $this->result($task, lock: true);
        });
    }

    private function validateDetails(string $kind, array $details, bool $complete): array
    {
        $required = $complete ? 'required' : 'nullable';
        $fields = [
            'title' => [$required, 'string', 'max:255'],
            'requested_date' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'reference_links' => ['sometimes', 'array', 'list'],
            'reference_links.*' => ['required', 'url:http,https', 'max:2048'],
        ];
        $fields += $kind === 'video' ? [
            'purpose' => [$required, 'string', 'max:4000'],
            'duration_seconds' => [$required, 'integer', 'min:1'],
            'concept' => [$required, 'string', 'max:4000'],
            'distribution_channel' => [$required, 'string', 'max:255'],
        ] : [
            'photo_kind' => [$required, 'in:product,model'],
            'subject' => [$required, 'string', 'max:4000'],
            'model' => ['nullable', 'string', 'max:255'],
        ];
        $rules = ['details' => 'array:'.implode(',', array_diff(array_keys($fields), ['reference_links.*']))];
        foreach ($fields as $key => $conditions) {
            $rules['details.'.$key] = $conditions;
        }
        $valid = Validator::make(['details' => $details], $rules)->validate()['details'];
        if (isset($valid['duration_seconds'])) {
            $valid['duration_seconds'] = (int) $valid['duration_seconds'];
        }

        return $valid;
    }

    private function version(Request $request): int
    {
        return (int) $request->validate(['version' => ['required', 'integer', 'min:1']])['version'];
    }

    private function result(object $task, int $status = 200, bool $lock = false): JsonResponse
    {
        return response()->json([
            'id' => $task->id, 'kind' => $task->kind, 'status' => $task->status, 'brief_version' => $task->brief_version,
            'orderer_id' => $task->orderer_id, 'created_by' => $task->created_by,
            'details' => $this->intake->brief($task, $lock), 'approved_brief_version' => $task->approved_brief_version,
            'submitted_at' => $task->submitted_at, 'brief_approved_at' => $task->brief_approved_at,
        ], $status);
    }
}
