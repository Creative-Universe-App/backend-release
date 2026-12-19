<?php

namespace App\Services\Production;

use Illuminate\Support\Facades\DB;

final class ProductionOutputAccess
{
    public function __construct(private SubmittedProductionRequests $requests) {}

    public function orderer(array $current, int $production): void
    {
        abort_unless($this->task($current, $production)->orderer_id === $current['user']->id, 404);
    }

    public function task(array $current, int $production, bool $lock = true): object
    {
        abort_unless($current['state'] === 'completed', 403);

        return $this->requests->find($production, lock: $lock);
    }

    public function assigned(array $current, object $task): bool
    {
        $actor = $current['user']->id;
        if ($task->kind === 'video') {
            return $current['role'] === 'creative_video' && $task->approved_brief_version !== null && $task->approved_brief_version === $task->brief_version
                && DB::table('video_assignment_events')->where(['production_request_id' => $task->id, 'stage' => 'editor', 'brief_version' => $task->brief_version])->latest('id')->value('user_id') === $actor;
        }

        return $task->kind === 'photo' && $task->moodboard_assignee_id === $actor && in_array($current['role'], ['creative_video', 'creative_video_analyst', 'content_creator'], true)
            && DB::table('production_photo_moodboards')->where('production_request_id', $task->id)->latest('version')->value('decision') === 'approved';
    }
}
