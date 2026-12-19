<?php

namespace App\Services\CreativeSpace;

use Illuminate\Support\Facades\DB;

final class PublishCreativeAssessment
{
    private const PARTS = ['collaborative', 'performance', 'hrd'];

    public function __construct(private CreativeAssessmentRecords $records, private ProductionAssessmentEvidence $production) {}

    public function publish(int $publisher, int $member, string $period, array $input): array
    {
        $productionIds = array_map('intval', $input['production_task_ids'] ?? []);
        sort($productionIds, SORT_NUMERIC);
        $reason = $input['production_evidence_reason'] ?? null;
        $query = $this->records->assessment($member, $period);
        $row = (clone $query)->lockForUpdate()->first();
        abort_if($row === null, 409);
        $reports = $this->records->reports($row->id);
        $existing = (clone $reports)->where('source_revision', $input['revision'])->first();
        if ($existing !== null) {
            $snapshot = $this->decode($existing->snapshot);
            abort_unless(($snapshot['evidence']['design']['task_id'] ?? null) === (isset($input['design_task_id']) ? (int) $input['design_task_id'] : null)
                && ($snapshot['evidence']['design']['reason'] ?? null) === ($input['evidence_reason'] ?? null), 409);
            abort_unless(array_column($snapshot['evidence']['production'] ?? [], 'task_id') === $productionIds
                && ($snapshot['evidence']['production'][0]['reason'] ?? null) === $reason, 409);

            return ['version' => $existing->version, 'total' => $snapshot['total']];
        }
        abort_unless($row->revision === (int) $input['revision'], 409);
        abort_if($row->correction === null && (clone $reports)->exists(), 409);
        $scores = $this->decode($row->scores);
        foreach (self::PARTS as $part) {
            abort_unless(is_int($scores[$part] ?? null), 409, 'Required assessment fields are incomplete.');
        }
        abort_if($row->attendance === null, 409, 'Attendance evidence is incomplete.');
        $ranges = $this->records->ranges($member, $period);
        $evidence = null;
        if (isset($input['design_task_id'])) {
            $task = DB::table('design_requests')->where('designer_id', $member)->whereNotNull('first_delivered_at')->find($input['design_task_id']);
            abort_unless($task !== null && array_any($ranges, static fn (array $range): bool => $range['role'] === 'creative_designer'
                && $task->first_delivered_at >= $range['start'] && $task->first_delivered_at < $range['end_exclusive']), 422);
            $evidence = ['task_id' => $task->id, 'sla_due_at' => $task->sla_due_at, 'first_delivered_at' => $task->first_delivered_at, 'reason' => $input['evidence_reason']];
        }
        $version = (int) $reports->max('version') + 1;
        $snapshot = ['version' => $version, 'period' => $period, 'rubric' => $this->decode($row->rubric), 'scores' => $scores, 'total' => array_sum($scores),
            'ranges' => $ranges, 'attendance' => $this->decode($row->attendance), 'evidence' => [
                'design' => $evidence, 'production' => $this->production->snapshot($productionIds, $member, $ranges, $reason),
            ]];
        DB::table('creative_assessment_reports')->insert(['assessment_id' => $row->id, 'publisher_id' => $publisher, 'version' => $version,
            'source_revision' => $row->revision, 'snapshot' => $this->encode($snapshot), 'published_at' => now()]);
        $query->update(['correction' => null]);

        return ['version' => $version, 'total' => $snapshot['total']];
    }

    private function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    private function decode(string $value): array
    {
        return json_decode($value, true, flags: JSON_THROW_ON_ERROR);
    }
}
