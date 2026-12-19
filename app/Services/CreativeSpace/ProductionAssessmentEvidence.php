<?php

namespace App\Services\CreativeSpace;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ProductionAssessmentEvidence
{
    public function snapshot(array $ids, int $member, array $ranges, ?string $reason): array
    {
        return array_map(fn (int $id): array => $this->task($id, $member, $ranges, $reason), $ids);
    }

    private function task(int $id, int $member, array $ranges, ?string $reason): array
    {
        $task = DB::table('production_requests')->where('status', 'completed')->find($id);
        $output = DB::table('production_outputs')->where('production_request_id', $id)->whereNotNull('accepted_at')->latest('version')->first();
        if ($task === null || $output === null || ! array_any($ranges, static fn (array $range): bool => $output->accepted_at >= $range['start'] && $output->accepted_at < $range['end_exclusive'])) {
            $this->unavailable();
        }

        $target = $moodboard = $publication = null;
        if ($task->kind === 'video') {
            $stages = DB::table('video_assignment_events')->where(['production_request_id' => $id, 'brief_version' => $task->approved_brief_version])
                ->where('created_at', '<=', $output->accepted_at)->latest('id')->get(['stage', 'user_id'])->unique('stage')
                ->filter(static fn (object $row): bool => $row->user_id === $member)->pluck('stage')->sort()->values()->all();
            $material = DB::table('video_preproduction_versions')->where(['production_request_id' => $id, 'brief_version' => $task->approved_brief_version])
                ->where('created_at', '<=', $output->accepted_at)->latest('id')->value('material');
            $target = $material === null ? null : (json_decode($material, true, flags: JSON_THROW_ON_ERROR)['target_final'] ?? null);
            $publication = DB::table('production_publication_records')->where('output_id', $output->id)->value('recorded_at');
        } else {
            $approved = DB::table('production_photo_moodboards')->where(['production_request_id' => $id, 'decision' => 'approved'])->latest('version')->first();
            $moodboard = $approved?->version;
            $stages = [];
            if ($approved?->author_id === $member) {
                $stages[] = 'moodboard';
            }
            if ($output->author_id === $member) {
                $stages[] = 'output';
            }
        }
        $agendas = DB::table('production_agendas as agendas')->join('production_agenda_tasks as links', 'links.agenda_id', '=', 'agendas.id')
            ->where(['links.task_id' => $id, 'agendas.pic' => $member])->where('agendas.status', '<>', 'cancelled')
            ->orderBy('agendas.id')->get(['agendas.id', 'agendas.date', 'agendas.status']);
        if ($stages === [] && $agendas->isEmpty()) {
            $this->unavailable();
        }

        return ['task_id' => $id, 'kind' => $task->kind, 'stages' => $stages, 'status' => $task->status, 'agendas' => $agendas->all(),
            'target_final' => $target, 'moodboard_version' => $moodboard, 'output_version' => $output->version,
            'reviewed_at' => $output->reviewed_at, 'accepted_at' => $output->accepted_at, 'publication_recorded_at' => $publication, 'reason' => $reason];
    }

    private function unavailable(): never
    {
        throw ValidationException::withMessages(['production_task_ids' => 'Production evidence is unavailable for this member and period.']);
    }
}
