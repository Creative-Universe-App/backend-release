<?php

namespace App\Http\Controllers\Portal\Operations;

use App\Services\Design\DesignRequestAccess;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalDatabaseHealth;
use App\Services\Portal\PortalSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class OperationsController
{
    public function __construct(private PortalSession $sessions) {}

    public function adminDashboard(Request $request, PortalAccountAccess $accounts): JsonResponse
    {
        $current = $this->sessions->current($request);
        abort_unless($current['state'] === 'completed' && $current['role'] === 'admin' && $current['provider'] === 'local', 403);
        try {
            $accountSummary = ['status' => 'available', 'active' => $accounts->activeAccounts()->count()];
        } catch (\Throwable $exception) {
            report($exception);
            $accountSummary = ['status' => 'unavailable', 'active' => null];
        }
        try {
            $approvals = ['status' => 'available', 'pending' => $accounts->pendingCreativeApplications()->count()];
        } catch (\Throwable $exception) {
            report($exception);
            $approvals = ['status' => 'unavailable', 'pending' => null];
        }

        return response()->json(['accounts' => $accountSummary, 'approvals' => $approvals, 'links' => [
            'tickets' => '/api/portal/support/tickets/summary', 'health' => '/api/portal/operations/database-health',
            'activity' => '/api/portal/operations/activity', 'approvals' => route('portal.creative-approvals', absolute: false),
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function leadership(Request $request, PortalAccountAccess $accounts, DesignRequestAccess $designAccess): JsonResponse
    {
        $current = $this->sessions->current($request);
        abort_unless($current['state'] === 'completed' && in_array($current['role'], CreativeRoleGroups::CREATIVE_LEADERS, true), 403);
        $roles = $current['role'] === 'spv' ? ['creative_designer'] : CreativeRoleGroups::CREATIVE_AGENTS;
        try {
            $count = $accounts->activeAccounts()->whereIn('user_roles.role', $roles)->count();
            $team = ['status' => 'available', 'active_agents' => $count];
        } catch (\Throwable $exception) {
            report($exception);
            $team = ['status' => 'unavailable', 'active_agents' => null];
        }

        try {
            $approvals = ['status' => 'available', 'pending' => $accounts->pendingCreativeApplications()->count()];
        } catch (\Throwable $exception) {
            report($exception);
            $approvals = ['status' => 'unavailable', 'pending' => null];
        }

        try {
            $design = ['status' => 'available', 'total' => $designAccess->supervised($current)->count(), 'destination' => '/api/portal/dashboard/leadership/design'];
        } catch (\Throwable $exception) {
            report($exception);
            $design = ['status' => 'unavailable', 'total' => null, 'destination' => '/api/portal/dashboard/leadership/design'];
        }

        return response()->json(['team' => $team, 'approvals' => $approvals, 'design' => $design, 'links' => [
            'tickets' => '/api/portal/support/tickets/summary',
            'approvals' => route('portal.creative-approvals', absolute: false),
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function leadershipDesign(Request $request, DesignRequestAccess $designAccess): JsonResponse
    {
        $current = $this->sessions->current($request);
        $list = $designAccess->supervised($current)->orderByDesc('requests.id')
            ->paginate(25, ['requests.id', 'requests.status', 'requests.designer_id', 'requests.target_date']);

        return response()->json($list)->header('Cache-Control', 'private, no-store');
    }

    public function health(Request $request, PortalDatabaseHealth $health): JsonResponse
    {
        $current = $this->sessions->current($request);
        abort_unless($current['state'] === 'completed' && $current['role'] === 'admin' && $current['provider'] === 'local', 403);

        return response()->json(['database' => $request->isMethod('post') ? $health->check($current['user']->id) : $health->latest(),
            'doran' => ['status' => 'not_checked'], 'scheduler' => ['status' => 'not_checked'],
            'backup' => ['status' => 'not_checked'], 'restore' => ['status' => 'not_checked']]);
    }

    public function activity(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);
        abort_unless($current['state'] === 'completed' && $current['role'] === 'admin' && $current['provider'] === 'local', 403);
        $input = $request->validate([
            'source' => ['sometimes', 'required', Rule::in(['accounts', 'access', 'authentication', 'support'])],
            'actor_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'target_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'action' => ['sometimes', 'required', 'string', 'max:32'],
            'from' => ['sometimes', 'required', 'date_format:Y-m-d H:i:s'],
            'to' => ['sometimes', 'required', 'date_format:Y-m-d H:i:s', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
        ]);
        $source = $input['source'] ?? 'accounts';
        $query = match ($source) {
            'access' => DB::table('account_access_events')->select(['id', 'actor_id', 'user_id as target_id', 'new_status as action', 'reason', 'created_at']),
            'authentication' => DB::table('auth_audit_events')->select(['id', 'user_id as target_id', 'reason_code as action', 'created_at'])->selectRaw('NULL as actor_id, NULL as reason'),
            'support' => DB::table('support_events')->select(['id', 'actor_id', 'ticket_id as target_id', 'note as reason', 'created_at'])->selectRaw('COALESCE(action_kind, status) as action'),
            default => DB::table('account_admin_events')->select(['id', 'actor_id', 'user_id as target_id', 'action', 'reason', 'created_at']),
        };
        $events = DB::query()->fromSub($query, 'events')
            ->when(isset($input['actor_id']), fn ($query) => $query->where('actor_id', $input['actor_id']))
            ->when(isset($input['target_id']), fn ($query) => $query->where('target_id', $input['target_id']))
            ->when(isset($input['action']), fn ($query) => $query->where('action', $input['action']))
            ->when(isset($input['from']), fn ($query) => $query->where('created_at', '>=', $input['from']))
            ->when(isset($input['to']), fn ($query) => $query->where('created_at', '<=', $input['to']))
            ->orderByDesc('id')->paginate(25, ['id', 'actor_id', 'target_id', 'action', 'reason', 'created_at']);
        $events->through(function (object $event) use ($source): object {
            $event->source = $source;

            return $event;
        });

        return response()->json($events)->header('Cache-Control', 'private, no-store');
    }
}
