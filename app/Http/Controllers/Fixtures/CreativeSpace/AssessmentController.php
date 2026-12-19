<?php

namespace App\Http\Controllers\Fixtures\CreativeSpace;

use App\Services\CreativeSpace\CreativeReportPdf;
use App\Services\Fixtures\PortalPrincipal;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class AssessmentController
{
    private const MAXIMUM = ['collaborative' => 30, 'performance' => 50, 'hrd' => 20];

    public function __construct(private PortalPrincipal $principal) {}

    public function save(Request $request, int $member, string $period): JsonResponse
    {
        [, $scopes, $admin] = $this->actor($request);
        abort_unless($admin || array_intersect($scopes, ['manager', 'spv', 'hrd']), 403);
        $data = $request->validate([
            'revision' => 'required|integer|min:0', 'scores' => 'required|array:collaborative,performance,hrd|min:1',
            'scores.collaborative' => 'nullable|integer|between:0,30', 'scores.performance' => 'nullable|integer|between:0,50',
            'scores.hrd' => 'nullable|integer|between:-100,20',
        ]);
        $scores = array_map(fn ($score) => $score === null ? null : (int) $score, $data['scores']);

        return DB::transaction(function () use ($member, $period, $data, $scores, $scopes, $admin) {
            $draft = $this->draft($member, $period);
            $draft->update(['revision' => DB::raw('revision')]);
            $ranges = $this->ranges($member, $period);
            foreach (array_keys($scores) as $part) {
                abort_unless($part === 'hrd' ? $admin || in_array('hrd', $scopes, true)
                    : in_array('manager', $scopes, true) || (in_array('spv', $scopes, true) && $this->designerOnly($ranges)), 403);
            }
            $draft->insertOrIgnore(['user_id' => $member, 'period' => $period]);
            $row = $draft->first();
            abort_unless($row->revision === (int) $data['revision'], 409);
            abort_if($this->reports($row->id)->exists() && $row->correction === null, 409);
            $draft->update(['scores' => json_encode($scores + json_decode($row->scores, true), JSON_THROW_ON_ERROR), 'revision' => $row->revision + 1]);

            return $this->json(['revision' => $row->revision + 1]);
        });
    }

    public function publish(Request $request, int $member, string $period): JsonResponse
    {
        [$actor, $scopes] = $this->actor($request);
        abort_unless(in_array('manager', $scopes, true), 403);
        $data = $request->validate([
            'revision' => 'required|integer|min:0', 'design_task_id' => 'sometimes|required|integer|min:1',
            'evidence_reason' => 'required_with:design_task_id|string|max:200',
        ]);
        abort_unless(isset($data['design_task_id']) === isset($data['evidence_reason']), 422);

        return DB::transaction(function () use ($actor, $member, $period, $data) {
            $draft = $this->draft($member, $period);
            // Acquire SQLite's writer slot before checking the draft or snapshot.
            $draft->update(['revision' => DB::raw('revision')]);
            $row = $draft->first();
            abort_if($row === null, 409);
            $existing = $this->reports($row->id)->where('revision', $data['revision'])->first();
            if ($existing !== null) {
                return $this->json(['total' => json_decode($existing->snapshot, true)['total']]);
            }
            abort_unless($row->revision === (int) $data['revision'], 409);
            abort_if($this->reports($row->id)->exists() && $row->correction === null, 409);
            $scores = json_decode($row->scores, true);
            foreach (self::MAXIMUM as $part => $maximum) {
                abort_unless(isset($scores[$part]) && is_int($scores[$part]) && $scores[$part] <= $maximum, 409);
            }
            $ranges = $this->ranges($member, $period);
            $snapshot = ['period' => $period, 'rubric' => ['version' => 'local-fixture-v1', 'maximum' => self::MAXIMUM],
                'scores' => $scores, 'total' => array_sum($scores), 'ranges' => $ranges,
                'evidence' => ['design' => $this->designEvidence($member, $ranges, $data)],
            ];
            DB::table('fixture_assessment_reports')->insert([
                'assessment_id' => $row->id, 'revision' => $row->revision, 'publisher_id' => $actor,
                'published_at' => now(), 'snapshot' => json_encode($snapshot + ['correction' => json_decode($row->correction ?? 'null', true)], JSON_THROW_ON_ERROR),
            ]);
            $draft->update(['correction' => null]);

            return $this->json(['total' => $snapshot['total']]);
        });
    }

    public function correct(Request $request, int $member, string $period): JsonResponse
    {
        [$actor, $scopes, $admin] = $this->actor($request);
        abort_unless($admin || in_array('manager', $scopes, true), 403);
        $data = $request->validate(['revision' => 'required|integer|min:0', 'reason' => 'required|string|max:200']);
        $draft = $this->draft($member, $period);
        $changed = $draft->where('revision', $data['revision'])->whereNull('correction')
            ->whereExists(DB::table('fixture_assessment_reports')->whereColumn('assessment_id', 'fixture_assessments.id')->where('revision', $data['revision']))
            ->update(['revision' => (int) $data['revision'] + 1, 'correction' => json_encode([
                'actor' => $actor, 'reason' => $data['reason'], 'opened_at' => now()->toDateTimeString(),
            ], JSON_THROW_ON_ERROR)]);
        abort_unless($changed === 1, 409);

        return $this->json(['revision' => (int) $data['revision'] + 1]);
    }

    public function summary(Request $request, int $member, string $period): JsonResponse
    {
        [$actor, $scopes, $admin, $creative] = $this->actor($request);
        abort_unless($admin || in_array('manager', $scopes, true) || ($creative && ($actor === $member || $this->activeCreative($member))), 403);

        return $this->json(['total' => $this->snapshot($member, $period)['total']]);
    }

    public function detail(Request $request, int $member, string $period): JsonResponse
    {
        return $this->json($this->detailProjection($request, $member, $period));
    }

    public function pdf(Request $request, int $member, string $period): Response
    {
        $report = $this->detailProjection($request, $member, $period);

        return response(CreativeReportPdf::render($report), headers: ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="creative-report.pdf"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function detailProjection(Request $request, int $member, string $period): array
    {
        [$actor, $scopes, $admin, $creative] = $this->actor($request);
        $full = $admin || in_array('manager', $scopes, true) || ($creative && $actor === $member);
        $spv = in_array('spv', $scopes, true);
        abort_unless($full || $spv, 403);
        $report = $this->snapshot($member, $period);
        if (! $full) {
            abort_unless($this->designerOnly($report['ranges']), 403);
            unset($report['scores']['hrd'], $report['total'], $report['rubric']['maximum']['hrd']);
        }
        unset($report['correction']);

        return $report;
    }

    private function actor(Request $request): array
    {
        [$id, $role, $provider] = $this->principal->resolve($request);
        $creative = $provider === 'doran' && $this->activeCreative($id);
        $scopes = $provider === 'doran' ? DB::table('fixture_assessment_grants')->where('user_id', $id)->pluck('scope')->all() : [];
        if (! $creative) {
            $scopes = array_intersect($scopes, ['hrd']);
        }

        return [$id, $scopes, $provider === 'local' && $role === 'admin', $creative];
    }

    private function activeCreative(int $member): bool
    {
        return DB::table('creative_memberships as memberships')->join('users', 'users.id', '=', 'memberships.user_id')
            ->join('departments', 'departments.id', '=', 'users.department_id')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')->join('onboarding_states', 'onboarding_states.user_id', '=', 'users.id')
            ->where('users.id', $member)->where('departments.code', 'creative')->where('onboarding_states.status', 'completed')
            ->where('user_roles.access_enabled', true)->whereColumn('user_roles.role', 'memberships.role')
            ->whereIn('memberships.role', array_diff(PortalPrincipal::DORAN_ROLES, ['member']))
            ->where('memberships.started_at', '<=', now())->whereNull('memberships.ended_at')->exists();
    }

    private function draft(int $member, string $period): Builder
    {
        abort_unless(preg_match('/\A[1-9][0-9]{3}-(0[1-9]|1[0-2])\z/', $period), 404);

        return DB::table('fixture_assessments')->where(['user_id' => $member, 'period' => $period]);
    }

    private function reports(int $assessment): Builder
    {
        return DB::table('fixture_assessment_reports')->where('assessment_id', $assessment);
    }

    private function snapshot(int $member, string $period): array
    {
        $assessment = $this->draft($member, $period)->value('id');
        abort_if($assessment === null, 404);
        $snapshot = $this->reports($assessment)->latest('revision')->value('snapshot');
        abort_if($snapshot === null, 404);

        return json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
    }

    private function ranges(int $member, string $period): array
    {
        $start = "$period-01 00:00:00";
        $end = Carbon::parse($start)->addMonth()->toDateTimeString();
        $ranges = DB::table('creative_memberships')->where('user_id', $member)->where('started_at', '<', $end)
            ->where(fn (Builder $query) => $query->whereNull('ended_at')->orWhere('ended_at', '>', $start))
            ->whereIn('role', [...array_diff(PortalPrincipal::DORAN_ROLES, ['member']), 'spv'])
            ->orderBy('started_at')->orderBy('id')->get()->map(fn ($row) => [
                'start' => max($start, $row->started_at), 'end_exclusive' => min($end, $row->ended_at ?? $end), 'role' => $row->role,
            ])->filter(fn ($range) => $range['start'] < $range['end_exclusive'])->values()->all();
        abort_if($ranges === [] || DB::table('fixture_assessment_grants')->where(['user_id' => $member, 'scope' => 'manager'])->exists(), 422);

        return $ranges;
    }

    private function designerOnly(array $ranges): bool
    {
        return array_unique(array_column($ranges, 'role')) === ['creative_designer'];
    }

    private function designEvidence(int $member, array $ranges, array $data): ?array
    {
        if (! isset($data['design_task_id'])) {
            return null;
        }
        $task = DB::table('fixture_design_requests')->where('designer_id', $member)->find($data['design_task_id'], ['id', 'sla_due_at', 'first_delivered_at']);
        abort_if($task === null || $task->first_delivered_at === null, 422);
        abort_unless(array_any($ranges, fn ($range) => $range['role'] === 'creative_designer'
            && $task->first_delivered_at >= $range['start'] && $task->first_delivered_at < $range['end_exclusive']), 422);

        return ['task_id' => $task->id, 'sla_due_at' => $task->sla_due_at, 'first_delivered_at' => $task->first_delivered_at, 'reason' => $data['evidence_reason']];
    }

    private function json(array $payload): JsonResponse
    {
        return response()->json($payload, headers: ['Cache-Control' => 'private, no-store']);
    }
}
