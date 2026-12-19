<?php

namespace App\Http\Controllers\Portal\ODCS\Design;

use App\Services\Design\DesignRequestAccess;
use App\Services\Portal\PortalSession;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class DesignHandoffController
{
    public function __construct(private PortalSession $sessions, private DesignRequestAccess $access) {}

    public function choose(Request $request, int $design): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $design): void {
            $task = $this->task($current, $design);
            abort_unless($task->user_id === $current['user']->id, 404);
            $input = $request->validate(['version' => ['required', 'integer', 'min:1'], 'mode' => ['required', 'in:softfile,print'],
                'ga_reference' => ['required_if:mode,print', 'prohibited_unless:mode,print', 'string', 'max:180']]);
            $version = (int) $input['version'];
            $old = DB::table('design_handoffs')->where('design_request_id', $design)->first();
            if ($old !== null) {
                abort_unless($old->mode === $input['mode'] && $old->version === $version && $old->ga_reference === ($input['ga_reference'] ?? null), 409);

                return;
            }
            $approved = DB::table('design_orderer_reviews')->where(['design_request_id' => $design, 'version' => $version, 'decision' => 'approve'])->exists();
            abort_unless($task->status === 'handoff' && $approved && DB::table('design_outputs')->where('design_request_id', $design)->max('version') === $version, 409);
            DB::table('design_handoffs')->insert(['design_request_id' => $design, 'version' => $version, 'mode' => $input['mode'],
                'ga_reference' => $input['ga_reference'] ?? null, 'chosen_at' => now()]);
        });

        return response()->noContent();
    }

    public function confirm(Request $request, int $design): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($design): void {
            $task = $this->task($current, $design);
            $query = DB::table('design_handoffs')->where('design_request_id', $design);
            $row = (clone $query)->first();
            abort_if($row === null, 409);
            $actor = $current['user']->id;
            abort_unless($row->mode === 'softfile' ? $task->user_id === $actor
                : $task->designer_id === $actor && in_array($current['role'], DesignRequestAccess::DESIGNER_ROLES, true), 404);
            if ($row->confirmed_at !== null) {
                abort_unless($row->confirmed_by === $actor, 409);

                return;
            }
            abort_unless($task->status === 'handoff', 409);
            $query->update(['confirmed_by' => $actor, 'confirmed_at' => now()]);
            DB::table('design_requests')->where('id', $design)->update(['status' => 'completed']);
        });

        return response()->noContent();
    }

    public function rate(Request $request, int $design): Response
    {
        $this->sessions->transaction($request, function (array $current) use ($request, $design): void {
            $task = $this->task($current, $design);
            abort_unless($task->user_id === $current['user']->id, 404);
            $query = DB::table('design_handoffs')->where('design_request_id', $design);
            $row = (clone $query)->first();
            abort_unless($task->status === 'completed' && $row?->confirmed_at !== null, 409);
            $stars = (int) $request->validate(['stars' => ['required', 'integer', 'between:1,5']])['stars'];
            if ($row->stars !== null) {
                abort_unless($row->stars === $stars, 409);

                return;
            }
            $query->update(['stars' => $stars, 'rated_at' => now()]);
        });

        return response()->noContent();
    }

    private function task(array $current, int $design): object
    {
        abort_unless($current['state'] === 'completed', 403);

        return $this->access->task($design, lock: true);
    }
}
