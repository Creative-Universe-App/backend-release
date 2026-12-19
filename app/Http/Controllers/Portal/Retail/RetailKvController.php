<?php

namespace App\Http\Controllers\Portal\Retail;

use App\Http\Responses\RetailBranchResponse;
use App\Services\Portal\PortalActor;
use App\Services\Portal\PortalSession;
use App\Services\Retail\ManageRetailKvTasks;
use App\Services\Retail\RetailKvAccess;
use App\Services\Retail\RetailKvFiles;
use App\Services\Retail\RetailKvPerformance;
use App\Services\Retail\RetailKvStatus;
use App\Services\Retail\UpdateRetailKvStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class RetailKvController
{
    public function __construct(
        private PortalSession $sessions,
        private ManageRetailKvTasks $changes,
        private RetailKvFiles $files,
        private RetailKvPerformance $performanceReport,
        private UpdateRetailKvStatus $statusChanges,
        private RetailKvAccess $access,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->access->visible($this->sessions->currentActor($request)->toSessionArray())->orderByDesc('id')->paginate(25));
    }

    public function designers(Request $request): JsonResponse
    {
        return response()->json($this->access->designers(
            $this->sessions->currentActor($request),
            fn () => $request->validate(['q' => ['sometimes', 'required', 'string', 'max:150']]),
        ));
    }

    public function storeTasks(Request $request, int $store): JsonResponse
    {
        $current = $this->sessions->currentActor($request);
        abort_unless(DB::table('retail_stores')->where('id', $store)->exists(), 404);

        return response()->json($this->access->visible($current->toSessionArray())->where('store_id', $store)->orderByDesc('id')->paginate(25));
    }

    public function show(Request $request, int $task): JsonResponse
    {
        return response()->json($this->access->details($this->sessions->currentActor($request), $task));
    }

    public function upload(Request $request, int $task): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request, $task): JsonResponse {
            [$file, $created] = $this->files->upload($actor, $task, fn () => $request->validate(['key' => ['required', 'uuid'], 'kind' => ['required', 'in:support,draft,design,proof'], 'file' => ['required', 'file']]));

            return response()->json($file, $created ? 201 : 200);
        });
    }

    public function file(Request $request, int $task, int $file): Response
    {
        [$bytes, $mime] = $this->files->download($this->sessions->currentActor($request), $task, $file);

        return response($bytes, 200, [
            'Content-Type' => $mime, 'Content-Disposition' => 'attachment',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function status(Request $request, int $task): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => response()->json(
            $this->statusChanges->change($actor, $task, fn () => $request->validate([
                'key' => ['required', 'uuid'], 'status' => ['required', 'in:'.implode(',', array_column(RetailKvStatus::cases(), 'value'))],
                'file_id' => ['required_if:status,draft_approved,design_approved,sent', 'integer'],
                'occurred_at' => ['required_if:status,draft_approved,design_approved,sent', 'date_format:Y-m-d H:i:s'],
                'note' => ['required_if:status,pending,cancelled', 'nullable', 'string', 'max:1000'],
            ])),
        ));
    }

    public function deadline(Request $request, int $task): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => response()->json(
            $this->statusChanges->changeDeadline($actor, $task, fn () => $request->validate(['deadline' => ['required', 'date_format:Y-m-d'], 'note' => ['required', 'string', 'max:1000']])),
        ));
    }

    public function reportAccess(Request $request, int $account): Response
    {
        $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => $this->changes->changeReportAccess($actor, $account, fn () => $request->validate(['granted' => ['required', 'boolean']])));

        return response()->noContent();
    }

    public function performance(Request $request): JsonResponse
    {
        return response()->json($this->performanceReport->compare(
            $this->sessions->currentActor($request),
            fn () => $request->validate([
                'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
                'compare_from' => ['required_with:compare_to', 'date_format:Y-m-d'],
                'compare_to' => ['required_with:compare_from', 'date_format:Y-m-d', 'after_or_equal:compare_from'],
            ]),
        ));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, function (PortalActor $actor) use ($request): JsonResponse {
            $result = $this->changes->create($actor, fn () => $request->validate([
                'key' => ['required', 'uuid'], 'store_id' => ['required_without:branch', 'prohibits:branch', 'integer', 'exists:retail_stores,id'],
                'branch' => ['required_without:store_id', 'array:key,name,location,official_branch_code,confirm_distinct'],
                'branch.key' => ['required_with:branch', 'uuid'],
                'branch.name' => ['required_with:branch', 'string', 'max:150'],
                'branch.location' => ['exclude_without:branch', 'required_without:branch.official_branch_code', 'nullable', 'string', 'max:250'],
                'branch.official_branch_code' => ['nullable', 'string', 'max:60'],
                'branch.confirm_distinct' => ['sometimes', 'boolean'],
                'vendor_id' => ['required', 'integer', 'exists:retail_vendors,id'], 'title' => ['nullable', 'string', 'max:180'],
                'vendor_pic' => ['nullable', 'string', 'max:180'], 'deadline' => ['nullable', 'date_format:Y-m-d'],
                'assignees' => ['required', 'array', 'list', 'min:1'], 'assignees.*' => ['required', 'integer', 'distinct'],
                'cc' => ['sometimes', 'array', 'list'], 'cc.*' => ['required', 'integer', 'distinct'],
            ]));
            if (isset($result['candidates'])) {
                return RetailBranchResponse::conflict($result['candidates']);
            }

            return response()->json(['id' => $result['id']], $result['created'] ? 201 : 200);
        });
    }

    public function people(Request $request, int $task): JsonResponse
    {
        return $this->sessions->transactionAsActor($request, fn (PortalActor $actor) => response()->json([
            'id' => $this->changes->updatePeople($actor, $task, fn () => $request->validate([
                'assignees' => ['sometimes', 'required', 'array', 'list', 'min:1'], 'assignees.*' => ['required', 'integer', 'distinct'],
                'cc' => ['sometimes', 'array', 'list'], 'cc.*' => ['required', 'integer', 'distinct'],
            ])),
        ]));
    }
}
