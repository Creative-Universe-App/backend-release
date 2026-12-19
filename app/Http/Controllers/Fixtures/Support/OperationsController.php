<?php

namespace App\Http\Controllers\Fixtures\Support;

use App\Services\Fixtures\PortalPrincipal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class OperationsController
{
    public function __construct(private PortalPrincipal $principal) {}

    public function overview(Request $request): JsonResponse
    {
        $this->authorize($request);

        return $this->json([
            'open_tickets' => DB::table('fixture_support_tickets')->where('status', 'open')->count(),
            'login_reports' => DB::table('fixture_support_login_tickets')->count(),
            'services' => ['database' => 'available', 'doran' => 'not_checked', 'scheduler' => 'not_checked', 'queue' => 'not_checked', 'backup' => 'not_checked'],
            'maintenance_actions' => false,
        ]);
    }

    public function audit(Request $request): JsonResponse
    {
        $this->authorize($request);

        return $this->json(DB::table('fixture_support_events')->latest('id')->limit(25)
            ->get(['ticket_id', 'actor_id', 'status', 'created_at']));
    }

    private function authorize(Request $request): void
    {
        [, $role] = $this->principal->resolve($request);
        abort_unless($role === 'admin', 403);
    }

    private function json(mixed $payload): JsonResponse
    {
        return response()->json($payload)->header('Cache-Control', 'private, no-store');
    }
}
