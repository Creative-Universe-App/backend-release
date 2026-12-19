<?php

namespace App\Http\Support;

use App\Services\Support\LoginTicketConflictException;
use App\Services\Support\LoginTicketIntake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class LoginTicketSubmission
{
    public function __construct(private LoginTicketIntake $intake) {}

    public function store(Request $request, string $table): JsonResponse
    {
        // Do not flash unverified contact details back into a browser session.
        abort_unless($request->expectsJson(), 406);
        $rules = [
            'key' => ['required', 'uuid'],
            'summary' => ['required', 'string', 'max:200'],
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'whatsapp' => ['required', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/D'],
        ];
        if (array_diff_key($request->all(), $rules) !== []) {
            throw ValidationException::withMessages(['report' => 'Unsupported report fields.']);
        }
        $input = $request->validate($rules);

        try {
            $ticket = $this->intake->record($input, $table);
        } catch (LoginTicketConflictException) {
            abort(409);
        }

        return response()->json([
            'reference' => $ticket['reference'],
            'message' => 'Laporan diterima. Petugas akan menghubungi melalui kontak yang kamu isi.',
        ], $ticket['created'] ? 201 : 200)->header('Cache-Control', 'private, no-store');
    }
}
