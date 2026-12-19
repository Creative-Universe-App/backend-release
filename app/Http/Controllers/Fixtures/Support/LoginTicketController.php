<?php

namespace App\Http\Controllers\Fixtures\Support;

use App\Http\Support\LoginTicketSubmission;
use App\Services\Fixtures\PortalPrincipal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class LoginTicketController
{
    public function __construct(private PortalPrincipal $principal) {}

    public function store(Request $request, LoginTicketSubmission $submission): JsonResponse
    {
        return $submission->store($request, 'fixture_support_login_tickets');
    }

    public function queue(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return $this->json(DB::table('fixture_support_login_tickets')->latest('id')->limit(25)->get(['reference', 'created_at']));
    }

    public function show(Request $request, string $reference): JsonResponse
    {
        $this->authorizeAdmin($request);
        $ticket = DB::table('fixture_support_login_tickets')->where('reference', $reference)
            ->first(['reference', 'summary', 'email', 'whatsapp', 'created_at']);
        abort_if($ticket === null, 404);

        return $this->json($ticket);
    }

    private function authorizeAdmin(Request $request): void
    {
        [, $role] = $this->principal->resolve($request);
        abort_unless($role === 'admin', 403);
    }

    private function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
