<?php

namespace App\Http\Controllers\Fixtures\ODCS\Photo;

use App\Http\Controllers\Controller;
use App\Services\Fixtures\PortalPrincipal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use stdClass;

final class PhotoController extends Controller
{
    public function __construct(private PortalPrincipal $principal) {}

    public function store(Request $request): JsonResponse
    {
        [$actor, $policy] = $this->context($request);
        $data = $request->validate(['kind' => 'required|in:product,model', 'brief' => 'required|string|max:4000']);
        $id = DB::table('fixture_photo_tasks')->insertGetId($data + ['orderer' => $actor, 'manager' => $policy['manager'], 'created_at' => now()]);

        return response()->json(['id' => $id], 201);
    }

    public function show(Request $request, int $photo): JsonResponse
    {
        [$actor, $policy] = $this->context($request);
        $task = $this->task($photo);
        abort_unless($actor === $task->orderer || $this->isManager($actor, $task, $policy) || $this->isPic($actor, $task, $policy), 403);

        return response()->json([
            'status' => $task->status, 'kind' => $task->kind, 'brief' => $task->brief,
            'moodboards' => DB::table('fixture_photo_moodboards')->where('task_id', $photo)->orderBy('version')
                ->get(['version', 'reference', 'decision', 'note', 'created_at', 'reviewed_at']),
            'result' => $task->result, 'received_at' => $task->received_at,
        ]);
    }

    public function execute(Request $request, int $photo, string $action): JsonResponse
    {
        [$actor, $policy] = $this->context($request);
        $task = $this->task($photo);
        abort_unless(match ($action) {
            'assign' => $this->isManager($actor, $task, $policy),
            'review', 'receive' => $actor === $task->orderer,
            'moodboard', 'offer' => $this->isPic($actor, $task, $policy),
        }, 403);

        return DB::transaction(function () use ($request, $task, $action, $actor, $policy) {
            $row = DB::table('fixture_photo_tasks')->where('id', $task->id);
            abort_unless((clone $row)->where('revision', $task->revision)->increment('revision') === 1, 409);
            $changes = match ($action) {
                'assign' => $this->assign($request, $task, $policy),
                'moodboard' => $this->submitMoodboard($request, $task, $actor),
                'review' => $this->reviewMoodboard($request, $task),
                'offer', 'receive' => $this->handoff($request, $task, $action),
            };
            $row->update($changes);

            return response()->json($row->first(['status', 'version']));
        });
    }

    private function context(Request $request): array
    {
        $policy = config('app.photo_fixture');
        abort_unless(DB::connection()->getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:'
            && is_int($policy['manager'] ?? null) && is_array($policy['crew'] ?? null), 404);
        [$id, , $provider] = $this->principal->resolve($request);
        abort_unless($provider === 'doran', 403);

        return [$id, $policy];
    }

    public function schedule(Request $request): JsonResponse
    {
        [$actor, $policy] = $this->context($request);
        abort_unless($actor === $policy['manager'], 403);
        $data = $request->validate([
            'photos' => 'required_without:videos|array|min:1|max:20', 'photos.*' => 'required|integer|min:1|distinct',
            'videos' => 'required_without:photos|array|min:1|max:20', 'videos.*' => 'required|integer|min:1|distinct',
            'pic' => 'required|integer|exists:users,id', 'date' => 'required|date_format:Y-m-d',
            'starts_at' => 'required|date_format:H:i', 'ends_at' => 'required|date_format:H:i|after:starts_at',
            'location' => 'required|alpha_dash:ascii|max:120', 'talent' => 'nullable|alpha_dash:ascii|max:120',
        ]);
        $pic = (int) $data['pic'];
        abort_unless(in_array($pic, $policy['crew'], true), 422);
        $videoPolicy = config('app.video_fixture');
        abort_if(isset($data['videos']) && (($videoPolicy['manager'] ?? null) !== $actor || ! in_array($pic, $videoPolicy['crew'] ?? [], true)), 403);

        return DB::transaction(function () use ($data, $actor, $pic) {
            // Take the SQLite write lock before checking task readiness and calendar conflicts.
            $id = DB::table('fixture_production_agendas')->insertGetId([
                'manager' => $actor, 'pic' => $pic, 'date' => $data['date'], 'starts_at' => $data['starts_at'],
                'ends_at' => $data['ends_at'], 'location' => $data['location'], 'talent' => $data['talent'] ?? null, 'created_at' => now(),
            ]);
            $conflict = DB::table('fixture_production_agendas')->where('id', '<>', $id)->where('date', $data['date'])
                ->where('starts_at', '<', $data['ends_at'])->where('ends_at', '>', $data['starts_at'])
                ->where(function ($query) use ($pic, $data) {
                    $query->where('pic', $pic)->orWhere('location', $data['location']);
                    if (isset($data['talent'])) {
                        $query->orWhere('talent', $data['talent']);
                    }
                })->exists();
            abort_if($conflict, 409);

            foreach (['photo' => ['pic', 'approved'], 'video' => ['shooter', 'shooting']] as $kind => [$assignment, $status]) {
                foreach ($data[$kind.'s'] ?? [] as $taskId) {
                    $task = DB::table('fixture_'.$kind.'_tasks')->find($taskId);
                    abort_unless($task !== null && $task->manager === $actor && $task->{$assignment} === $pic, 403);
                    $links = DB::table('fixture_production_agenda_'.$kind.'s');
                    abort_unless($task->status === $status && ! (clone $links)->where('task_id', $taskId)->exists(), 409);
                    $links->insert(['agenda_id' => $id, 'task_id' => $taskId]);
                }
            }

            return response()->json(['id' => $id], 201);
        });
    }

    public function agenda(Request $request, int $agenda): JsonResponse
    {
        [$actor, $policy] = $this->context($request);
        $session = $this->agendaRow($agenda);
        abort_unless(($actor === $session->manager && $actor === $policy['manager']) || $this->isPic($actor, $session, $policy), 403);

        return response()->json((array) $session + [
            'photos' => DB::table('fixture_production_agenda_photos')->where('agenda_id', $agenda)->orderBy('task_id')->pluck('task_id'),
            'videos' => DB::table('fixture_production_agenda_videos')->where('agenda_id', $agenda)->orderBy('task_id')->pluck('task_id'),
        ]);
    }

    public function finishAgenda(Request $request, int $agenda): JsonResponse
    {
        [$actor, $policy] = $this->context($request);
        $session = $this->agendaRow($agenda);
        abort_unless($this->isPic($actor, $session, $policy), 403);
        $note = $request->validate(['note' => 'nullable|string|max:2000'])['note'] ?? null;
        abort_unless(DB::table('fixture_production_agendas')->where('id', $agenda)->whereNull('finished_at')
            ->update(['finished_at' => now(), 'note' => $note]) === 1, 409);

        return response()->json(['status' => 'done']);
    }

    private function agendaRow(int $agenda): stdClass
    {
        $session = DB::table('fixture_production_agendas')->find($agenda);
        abort_if($session === null, 404);

        return $session;
    }

    private function handoff(Request $request, stdClass $task, string $action): array
    {
        $reference = $request->validate(['reference' => 'required|alpha_dash:ascii|max:120'])['reference'];
        if ($action === 'receive') {
            abort_unless($task->status === 'handoff' && $task->result === $reference, 409);

            return ['status' => 'done', 'received_at' => now()];
        }

        abort_unless($task->status === 'approved' && DB::table('fixture_production_agenda_photos as link')
            ->join('fixture_production_agendas as agenda', 'agenda.id', '=', 'link.agenda_id')
            ->where('link.task_id', $task->id)->whereNotNull('agenda.finished_at')->exists(), 409);

        return ['status' => 'handoff', 'result' => $reference, 'offered_at' => now()];
    }

    private function task(int $photo): stdClass
    {
        $task = DB::table('fixture_photo_tasks')->find($photo);
        abort_if($task === null, 404);

        return $task;
    }

    private function isManager(int $actor, stdClass $task, array $policy): bool
    {
        return $actor === $task->manager && $actor === $policy['manager'];
    }

    private function isPic(int $actor, stdClass $task, array $policy): bool
    {
        return $actor === $task->pic && in_array($actor, $policy['crew'], true);
    }

    private function assign(Request $request, stdClass $task, array $policy): array
    {
        abort_unless($task->status === 'preparation' && $task->version === 0, 409);
        $pic = (int) $request->validate(['pic' => 'required|integer|exists:users,id'])['pic'];
        abort_unless($pic !== $task->orderer && in_array($pic, $policy['crew'], true), 422);

        return ['pic' => $pic];
    }

    private function submitMoodboard(Request $request, stdClass $task, int $actor): array
    {
        abort_unless($task->status === 'preparation', 409);
        $reference = $request->validate(['reference' => 'required|alpha_dash:ascii|max:120'])['reference'];
        $version = $task->version + 1;
        DB::table('fixture_photo_moodboards')->insert([
            'task_id' => $task->id, 'version' => $version, 'reference' => $reference, 'author' => $actor, 'created_at' => now(),
        ]);

        return ['version' => $version, 'status' => 'review'];
    }

    private function reviewMoodboard(Request $request, stdClass $task): array
    {
        $data = $request->validate(['version' => 'required|integer|min:1', 'decision' => 'required|in:approve,revise', 'note' => 'required_if:decision,revise|nullable|string|max:2000']);
        abort_unless($task->status === 'review' && $task->version === (int) $data['version'], 409);
        DB::table('fixture_photo_moodboards')->where('task_id', $task->id)->where('version', $task->version)->update([
            'decision' => $data['decision'], 'note' => $data['note'] ?? null, 'reviewed_at' => now(),
        ]);

        return ['status' => $data['decision'] === 'approve' ? 'approved' : 'preparation'];
    }
}
