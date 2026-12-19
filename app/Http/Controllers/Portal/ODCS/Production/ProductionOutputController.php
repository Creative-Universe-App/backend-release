<?php

namespace App\Http\Controllers\Portal\ODCS\Production;

use App\Services\Portal\PortalSession;
use App\Services\Production\ProductionOutputAccess;
use App\Services\Production\ProductionOutputChanges;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ProductionOutputController
{
    public function __construct(private PortalSession $sessions, private ProductionOutputAccess $outputAccess, private ProductionOutputChanges $outputChanges) {}

    public function index(Request $request, int $production): JsonResponse
    {
        $current = $this->sessions->current($request);
        $task = $this->outputAccess->task($current, $production, false);
        $internal = $current['role'] === 'manager' || $this->outputAccess->assigned($current, $task);
        abort_unless($internal || $task->orderer_id === $current['user']->id, 404);
        $fields = ['id', 'version', 'reference', 'decision', 'accepted_at'];
        $rows = $this->outputChanges->outputs($production)->latest('version')
            ->when(! $internal, fn (Builder $query) => $query->where('decision', 'approved'))
            ->paginate(25, $internal ? [...$fields, 'working_reference', 'feedback', 'orderer_feedback'] : $fields);

        return response()->json($rows)->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, int $production): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $production): JsonResponse {
            $task = $this->outputAccess->task($current, $production);
            abort_unless($this->outputAccess->assigned($current, $task), 403);
            $input = $request->validate(['key' => ['required', 'uuid'], 'reference' => ['required', 'url:https', 'max:2048'],
                'working_reference' => ['nullable', 'url:https', 'max:2048']]);
            [$payload, $created] = $this->outputChanges->submit($task, $production, $current['user']->id, $input);

            return response()->json($payload, $created ? 201 : 200);
        });
    }

    public function review(Request $request, int $production, int $output): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $production, $output): void {
            $task = $this->outputAccess->task($current, $production);
            abort_unless($current['role'] === 'manager', 403);
            $input = $request->validate(['decision' => ['required', 'in:approved,changes_requested'], 'feedback' => ['required_if:decision,changes_requested', 'nullable', 'string', 'max:4000']]);
            $this->outputChanges->review($task, $production, $output, $current['user']->id, $input);
        });

        return response()->noContent();
    }

    public function revise(Request $request, int $production, int $output): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $production, $output): void {
            $this->outputAccess->orderer($current, $production);
            $row = $this->outputChanges->latest($production, $output);
            abort_unless($row->decision === 'approved' && $row->accepted_at === null, 409);
            $feedback = $request->validate(['feedback' => ['required', 'string', 'max:4000']])['feedback'];
            $this->outputChanges->revise($production, $output, $row, $feedback);
        });

        return response()->noContent();
    }

    public function accept(Request $request, int $production, int $output): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($production, $output): void {
            $this->outputAccess->orderer($current, $production);
            $this->outputChanges->accept($production, $output);
        });

        return response()->noContent();
    }

    public function publication(Request $request, int $production, int $output): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $production, $output): void {
            $this->outputAccess->orderer($current, $production);
            abort_if($this->outputChanges->latest($production, $output)->accepted_at === null, 409);
            $reference = $request->validate(['reference' => ['required', 'url:https', 'max:2048']])['reference'];
            $this->outputChanges->recordPublication($output, $current['user']->id, $reference);
        });

        return response()->noContent();
    }
}
