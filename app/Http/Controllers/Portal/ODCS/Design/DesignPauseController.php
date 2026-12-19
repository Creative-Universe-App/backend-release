<?php

namespace App\Http\Controllers\Portal\ODCS\Design;

use App\Services\Design\DesignRequestAccess;
use App\Services\Design\DesignWorkPauses;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DesignPauseController
{
    public function __construct(
        private PortalSession $sessions,
        private DesignWorkPauses $workflow,
        private DesignRequestAccess $access,
        private PortalAccountAccess $accounts,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);
        $role = $current['role'];
        abort_unless($current['state'] === 'completed' && in_array($role, ['manager', ...DesignRequestAccess::DESIGNER_ROLES], true), 403);
        $input = $request->validate([
            'design_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'status' => ['sometimes', 'required', 'in:pending,approved,rejected,superseded'],
        ]);
        $subordinates = array_values(array_filter(DesignRequestAccess::DESIGNER_ROLES, fn ($roleToManage) => $this->accounts->canManage($role, $roleToManage)));
        $queue = DB::table('design_work_pauses as pauses')->join('design_work_sessions as sessions', 'sessions.id', '=', 'pauses.work_session_id')
            ->join('design_requests as tasks', 'tasks.id', '=', 'sessions.design_request_id')
            ->join('user_roles as roles', 'roles.user_id', '=', 'tasks.designer_id')
            ->where(fn (Builder $query) => $query->where('tasks.designer_id', $current['user']->id)->orWhereIn('roles.role', $subordinates))
            ->when(isset($input['design_id']), fn (Builder $query) => $query->where('tasks.id', $input['design_id']))
            ->when(isset($input['status']), fn (Builder $query) => $query->where('pauses.status', $input['status']));

        return response()->json($queue->orderByDesc('pauses.id')->paginate(25, ['pauses.*', 'tasks.id as design_request_id'])
            ->through($this->details(...)));
    }

    public function requestPause(Request $request, int $design): JsonResponse
    {
        return $this->open($request, $design, direct: false);
    }

    public function pause(Request $request, int $design): JsonResponse
    {
        return $this->open($request, $design, direct: true);
    }

    public function decide(Request $request, int $design, int $pause): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $design, $pause): JsonResponse {
            $task = $this->access->task($design, lock: true);
            $this->requireSupervisor($current, $task);
            $input = $request->validate([
                'decision' => ['required', 'in:approved,rejected'], 'reason' => ['nullable', 'string', 'max:4000'],
            ]);

            return response()->json($this->details($this->workflow->decide($design, $pause, $task, $current, $input)));
        });
    }

    private function open(Request $request, int $design, bool $direct): JsonResponse
    {
        return $this->sessions->transaction($request, function (array $current) use ($request, $design, $direct): JsonResponse {
            $task = $this->access->task($design, lock: true);
            $actor = $current['user']->id;
            if ($direct) {
                $this->requireSupervisor($current, $task);
            } else {
                abort_unless($current['state'] === 'completed' && in_array($current['role'], DesignRequestAccess::DESIGNER_ROLES, true), 403);
                abort_unless($actor === $task->designer_id, 404);
            }
            $input = $request->validate([
                'key' => ['required', 'uuid'], 'session_id' => ['required', 'integer', 'min:1'], 'reason' => ['nullable', 'string', 'max:4000'],
            ]);
            [$record, $created] = $this->workflow->open($design, $task, $actor, $direct, $input);

            return response()->json($this->details($record), $created ? 201 : 200);
        });
    }

    private function requireSupervisor(array $current, object $task): void
    {
        abort_unless($current['state'] === 'completed' && in_array($current['role'], CreativeRoleGroups::CREATIVE_LEADERS, true), 403);
        $assignee = DB::table('user_roles')->where('user_id', $task->designer_id)->value('role');
        abort_unless($assignee !== null && $this->accounts->canManage($current['role'], $assignee), 403);
    }

    private function details(object $pause): array
    {
        $result = (array) $pause;
        unset($result['action_key']);

        return $result;
    }
}
