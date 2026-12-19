<?php

namespace App\Http\Controllers\Portal\ODCS\Production;

use App\Services\Portal\PortalSession;
use App\Services\Production\ProductionAgendaChanges;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class ProductionAgendaController
{
    public function __construct(private PortalSession $sessions, private ProductionAgendaChanges $agendaChanges) {}

    public function store(Request $request): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request): JsonResponse {
            $actor = $this->manager($current);
            $input = $request->validate($this->slotRules() + ['tasks' => ['required', 'array', 'list', 'min:1', 'max:20'],
                'tasks.*' => ['required', 'integer', 'min:1', 'distinct'], 'pic' => ['required', 'integer', 'min:1']]);
            $id = $this->agendaChanges->schedule($actor, $input['tasks'], (int) $input['pic'], $this->slot($input));

            return response()->json(['id' => $id, 'revision' => 1], 201);
        });
    }

    public function show(Request $request, int $agenda): JsonResponse
    {
        $current = $this->sessions->current($request);
        abort_unless($current['state'] === 'completed', 403);
        $session = $this->agendaChanges->agenda($agenda);
        $actor = $current['user']->id;
        $staff = $current['role'] === 'manager' || ($session->pic === $actor && in_array($current['role'], ProductionAgendaChanges::CREW, true));
        $links = DB::table('production_agenda_tasks as links')->join('production_requests as tasks', 'tasks.id', '=', 'links.task_id')
            ->where('links.agenda_id', $agenda)->when(! $staff, fn (Builder $query) => $query->where('tasks.orderer_id', $actor))
            ->orderBy('links.task_id')->pluck('links.task_id');
        abort_if(! $staff && $links->isEmpty(), 404);
        $data = (array) $session + ['tasks' => $links];
        if ($staff) {
            $data['history'] = DB::table('production_agenda_events')->where('agenda_id', $agenda)->orderBy('revision')
                ->get(['revision', 'action', 'reason', 'created_at']);
        } else {
            unset($data['talent'], $data['created_by']);
        }

        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, int $agenda): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $agenda): JsonResponse {
            $actor = $this->manager($current);
            $input = $request->validate($this->slotRules() + $this->changeRules());
            $revision = $this->agendaChanges->reschedule($actor, $agenda, (int) $input['revision'], $input['reason'], $this->slot($input));

            return response()->json(['revision' => $revision]);
        });
    }

    public function cancel(Request $request, int $agenda): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $agenda): void {
            $actor = $this->manager($current);
            $input = $request->validate($this->changeRules());
            $this->agendaChanges->cancel($actor, $agenda, (int) $input['revision'], $input['reason']);
        });

        return response()->noContent();
    }

    private function manager(array $current): int
    {
        abort_unless($current['state'] === 'completed' && $current['role'] === 'manager', 403);

        return $current['user']->id;
    }

    private function slotRules(): array
    {
        return ['date' => ['required', 'date_format:Y-m-d'], 'starts_at' => ['required', 'date_format:H:i'],
            'ends_at' => ['required', 'date_format:H:i', 'after:starts_at'], 'location' => ['required', 'string', 'max:120'], 'talent' => ['nullable', 'string', 'max:120']];
    }

    private function changeRules(): array
    {
        return ['revision' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000']];
    }

    private function slot(array $input): array
    {
        return array_intersect_key($input, $this->slotRules()) + ['talent' => null];
    }
}
