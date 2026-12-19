<?php

namespace App\Services\Design;

use App\Services\Portal\PortalActor;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class DesignOutputs
{
    public function __construct(
        private DesignRequestAccess $access,
        private DesignTimer $timer,
        private DesignOutputReviews $reviews,
    ) {}

    public function submit(PortalActor $current, int $design, Closure $validate): array
    {
        $task = $this->access->lockAssignedTask($current, $design);
        $input = $validate();
        $file = $input['file'] ?? null;
        $bytes = $file?->getContent();
        $filename = $file === null ? null : substr(preg_replace('/[^a-zA-Z0-9_.-]/', '_', $file->getClientOriginalName()), 0, 180);
        $key = strtolower($input['key']);
        $outputs = DB::table('design_outputs')->where('design_request_id', $design);
        $existing = (clone $outputs)->where('submit_key', $key)->lockForUpdate()->first();
        if ($existing !== null) {
            abort_unless($existing->author_id === $task->designer_id && $existing->output === $input['output'], 409);
            $saved = DB::table('design_output_files')->where(['design_request_id' => $design, 'version' => $existing->version])->first();
            abort_unless($file === null ? $saved === null : $saved !== null && $saved->filename === $filename && hash_equals($saved->content_hash, hash('sha256', $bytes)), 409);

            return [$task, $existing->version, false];
        }
        abort_unless($task->status === DesignRequestStatus::Working->value, 409);
        $active = DB::table('design_work_sessions')->where(['design_request_id' => $design, 'active_designer_id' => $task->designer_id])->lockForUpdate()->first();
        abort_if($active === null, 409);
        $version = 1 + (int) $outputs->orderByDesc('version')->lockForUpdate()->value('version');
        $at = now();
        DB::table('design_outputs')->insert([
            'design_request_id' => $design, 'version' => $version, 'author_id' => $task->designer_id,
            'submit_key' => $key, 'output' => $input['output'], 'submitted_at' => $at,
        ]);
        if ($file !== null) {
            DB::table('design_output_files')->insert(['design_request_id' => $design, 'version' => $version, 'filename' => $filename,
                'content_hash' => hash('sha256', $bytes), 'contents' => base64_encode($bytes)]);
        }
        $this->timer->stop($active->id, 'output_submitted');
        DB::table('design_requests')->where('id', $design)->update(['status' => DesignRequestStatus::SpvReview->value]);

        return [$this->access->task($design), $version, true];
    }

    public function file(PortalActor $current, int $design, int $version): array
    {
        $task = $this->access->readable($current, $design);
        $key = ['design_request_id' => $design, 'version' => $version];
        if ($task->user_id === $current->user->id) {
            abort_unless(DB::table('design_output_reviews')->where($key)->where('decision', 'approve')->exists(), 404);
        }
        $file = DB::table('design_output_files')->where($key)->first();
        abort_if($file === null, 404);
        $bytes = base64_decode($file->contents, true);
        abort_unless(is_string($bytes) && hash_equals($file->content_hash, hash('sha256', $bytes)), 404);

        return [$bytes, $file->filename];
    }

    public function visible(PortalActor $current, int $design): LengthAwarePaginator
    {
        $task = $this->access->readable($current, $design);
        $outputs = DB::table('design_outputs as outputs')->where('outputs.design_request_id', $design)
            ->leftJoin('design_output_reviews as reviews', fn ($join) => $join->on('reviews.design_request_id', '=', 'outputs.design_request_id')
                ->on('reviews.version', '=', 'outputs.version'))
            ->leftJoin('design_orderer_reviews as orderer', fn ($join) => $join->on('orderer.design_request_id', '=', 'outputs.design_request_id')
                ->on('orderer.version', '=', 'outputs.version'))
            ->leftJoin('design_revision_work as revisions', fn ($join) => $join->on('revisions.design_request_id', '=', 'outputs.design_request_id')
                ->on('revisions.version', '=', 'outputs.version'));
        if ($current->user->id === $task->user_id) {
            $outputs->where('reviews.decision', 'approve');
        }

        return $outputs->orderByDesc('outputs.version')->paginate(25, [
            'outputs.version', 'outputs.author_id', 'outputs.output', 'outputs.submitted_at',
            'reviews.decision', 'reviews.reviewed_at',
            'orderer.decision as orderer_decision', 'orderer.revision_kind', 'orderer.reason as orderer_reason',
            'orderer.outcome as orderer_outcome', 'orderer.reviewed_at as orderer_reviewed_at',
            'revisions.estimated_minutes', 'revisions.estimated_date', 'revisions.resolved_output_version',
        ])->through(function (object $output): object {
            $output->orderer_due_at = $output->decision === 'approve' ? $this->reviews->ordererDeadline($output->reviewed_at)->toDateTimeString() : null;

            return $output;
        });
    }
}
