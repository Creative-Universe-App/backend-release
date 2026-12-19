<?php

namespace App\Services\CreativeSpace;

use App\Services\Portal\CreativeRoleGroups;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class CreativeAssessmentRecords
{
    public function ranges(int $member, string $period): array
    {
        $start = CarbonImmutable::parse("$period-01", 'Asia/Jakarta');
        $end = $start->addMonth()->utc()->toDateTimeString();
        $from = $start->utc()->toDateTimeString();
        $ranges = DB::table('creative_memberships')->where('user_id', $member)->where('started_at', '<', $end)
            ->where(fn (Builder $query) => $query->whereNull('ended_at')->orWhere('ended_at', '>', $from))
            ->whereIn('role', [...CreativeRoleGroups::CREATIVE_AGENTS, 'spv'])->orderBy('started_at')->orderBy('id')->get()->map(static fn (object $item): array => [
                'role' => $item->role, 'start' => max($from, $item->started_at), 'end_exclusive' => min($end, $item->ended_at ?? $end),
            ])->filter(static fn (array $range): bool => $range['start'] < $range['end_exclusive'])->values()->all();
        abort_if($ranges === [], 422, 'No eligible membership for the assessment period.');

        return $ranges;
    }

    public function assessment(int $member, string $period): Builder
    {
        return DB::table('creative_assessments')->where(['user_id' => $member, 'period' => $period]);
    }

    public function reports(int $assessment): Builder
    {
        return DB::table('creative_assessment_reports')->where('assessment_id', $assessment);
    }
}
