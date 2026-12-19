<?php

namespace App\Services\Production;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ProductionOutputChanges
{
    public function submit(object $task, int $production, int $actor, array $input): array
    {
        $key = strtolower($input['key']);
        $working = $input['working_reference'] ?? null;
        $old = $this->outputs($production)->where('action_key', $key)->first();
        if ($old !== null) {
            abort_unless($old->author_id === $actor && $old->reference === $input['reference'] && $old->working_reference === $working, 409);

            return [['id' => $old->id, 'version' => $old->version], false];
        }
        $last = $this->outputs($production)->latest('version')->first();
        abort_if($task->status === 'completed' || ($last !== null && $last->decision !== 'changes_requested' && $last->revision_requested_at === null), 409);
        $version = ($last?->version ?? 0) + 1;
        $id = DB::table('production_outputs')->insertGetId(['production_request_id' => $production, 'author_id' => $actor,
            'version' => $version, 'action_key' => $key, 'reference' => $input['reference'], 'working_reference' => $working, 'created_at' => now()]);

        return [['id' => $id, 'version' => $version], true];
    }

    public function review(object $task, int $production, int $output, int $actor, array $input): void
    {
        $row = $this->latest($production, $output);
        $feedback = $input['feedback'] ?? null;
        if ($row->decision !== null) {
            abort_unless($row->decision === $input['decision'] && $row->feedback === $feedback && $row->reviewed_by === $actor, 409);

            return;
        }
        abort_if($task->status === 'completed', 409);
        $this->outputs($production)->where('id', $output)->update(['decision' => $input['decision'], 'feedback' => $feedback, 'reviewed_by' => $actor, 'reviewed_at' => now()]);
    }

    public function revise(int $production, int $output, object $row, string $feedback): void
    {
        if ($row->revision_requested_at === null) {
            $this->outputs($production)->where('id', $output)->update(['revision_requested_at' => now(), 'orderer_feedback' => $feedback]);
        } else {
            abort_unless($row->orderer_feedback === $feedback, 409);
        }
    }

    public function accept(int $production, int $output): void
    {
        $row = $this->latest($production, $output);
        abort_unless($row->decision === 'approved' && $row->revision_requested_at === null, 409);
        if ($row->accepted_at === null) {
            $this->outputs($production)->where('id', $output)->update(['accepted_at' => now()]);
            DB::table('production_requests')->where('id', $production)->update(['status' => 'completed']);
        }
    }

    public function recordPublication(int $output, int $actor, string $reference): void
    {
        $table = DB::table('production_publication_records');
        $previous = (clone $table)->where('output_id', $output)->value('reference');
        abort_if($previous !== null && $previous !== $reference, 409);
        if ($previous === null) {
            $table->insert(['output_id' => $output, 'recorded_by' => $actor, 'reference' => $reference, 'recorded_at' => now()]);
        }
    }

    public function outputs(int $production): Builder
    {
        return DB::table('production_outputs')->where('production_request_id', $production);
    }

    public function latest(int $production, int $id): object
    {
        $row = $this->outputs($production)->latest('version')->first();
        abort_unless($row !== null && $row->id === $id, 409);

        return $row;
    }
}
