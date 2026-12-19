<?php

namespace App\Http\Controllers\Portal\CreativeSpace;

use App\Services\CreativeSpace\CreativeReportPdf;
use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalAccountAccess;
use App\Services\Portal\PortalSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class CreativeReportController
{
    public function __construct(private PortalSession $sessions, private PortalAccountAccess $accounts) {}

    public function summary(Request $request, int $member, string $period): JsonResponse
    {
        $current = $this->sessions->current($request);
        $staff = in_array($current['role'], ['manager', 'admin'], true);
        $creative = in_array($current['role'], [...CreativeRoleGroups::CREATIVE_AGENTS, 'spv'], true);
        $own = $creative && $member === $current['user']->id;
        $peer = in_array($current['role'], CreativeRoleGroups::CREATIVE_AGENTS, true) && ! $own;
        abort_unless($current['state'] === 'completed' && ($staff || $own || $peer), 403);
        if ($peer) {
            abort_unless($this->accounts->activeAccounts()->where('users.id', $member)->whereIn('user_roles.role', CreativeRoleGroups::CREATIVE_AGENTS)->exists(), 403);
        }
        $report = $this->snapshot($request, $member, $period, $staff);
        if ($peer) {
            abort_if(array_diff(array_column($report['ranges'], 'role'), CreativeRoleGroups::CREATIVE_AGENTS) !== [], 403);
        }

        return response()->json(['version' => $report['version'], 'total' => $report['total']])->header('Cache-Control', 'private, no-store');
    }

    public function detail(Request $request, int $member, string $period): JsonResponse
    {
        return response()->json($this->projection($request, $member, $period))->header('Cache-Control', 'private, no-store');
    }

    public function pdf(Request $request, int $member, string $period): Response
    {
        $report = $this->projection($request, $member, $period);

        return response(CreativeReportPdf::render($report), headers: ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="creative-report.pdf"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function projection(Request $request, int $member, string $period): array
    {
        $current = $this->sessions->current($request);
        $staff = in_array($current['role'], ['manager', 'admin'], true);
        $own = $member === $current['user']->id && in_array($current['role'], [...CreativeRoleGroups::CREATIVE_AGENTS, 'spv'], true);
        abort_unless($current['state'] === 'completed' && ($staff || $own || $current['role'] === 'spv'), 403);
        $report = $this->snapshot($request, $member, $period, $staff || ($current['role'] === 'spv' && ! $own));
        if (! $own && ! $staff) {
            abort_unless(array_values(array_unique(array_column($report['ranges'], 'role'))) === ['creative_designer'], 403);
            unset($report['scores']['hrd'], $report['rubric']['minimum']['hrd'], $report['rubric']['maximum']['hrd'], $report['attendance'], $report['total']);
        } elseif ($own && ! $staff) {
            unset($report['evidence']['design']['reason']);
        }
        if (! $staff) {
            unset($report['evidence']['production']);
        }

        return $report;
    }

    private function snapshot(Request $request, int $member, string $period, bool $history): array
    {
        $version = $request->validate(['version' => ['sometimes', 'required', 'integer', 'min:1']])['version'] ?? null;
        abort_if($version !== null && ! $history, 403);
        $row = DB::table('creative_assessment_reports as reports')->join('creative_assessments as drafts', 'drafts.id', '=', 'reports.assessment_id')
            ->where(['drafts.user_id' => $member, 'drafts.period' => $period])->when($version !== null, fn (Builder $query) => $query->where('reports.version', $version))
            ->orderByDesc('reports.version')->value('reports.snapshot');
        abort_if($row === null, 404);

        return json_decode($row, true, flags: JSON_THROW_ON_ERROR);
    }
}
