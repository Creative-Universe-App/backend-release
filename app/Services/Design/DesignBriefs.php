<?php

namespace App\Services\Design;

use App\Services\Notifications\PortalNotificationStore;
use App\Services\Portal\PortalActor;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DesignBriefs
{
    public function __construct(
        private DesignPlanning $planning,
        private PortalNotificationStore $notifications,
        private DesignRequestAccess $access,
    ) {}

    public function newRequest(object $draft, int $author): int
    {
        if ($draft->title === null || $draft->brief === null || $draft->mode === null
            || ($draft->mode === 'manual') !== ($draft->requested_date !== null)) {
            throw ValidationException::withMessages(['draft' => 'Complete the title, brief and deadline selection.']);
        }
        $plan = $this->plan($draft, $draft->user_id);
        $id = DB::table('design_requests')->insertGetId([
            'draft_id' => $draft->id, 'designer_id' => $draft->designer_id, 'category_code' => $draft->category_code,
            'status' => 'pending', 'requested_date' => $draft->requested_date, 'target_date' => $this->target($plan, $draft->requested_date),
            'submitted_at' => now(),
        ]);
        $this->store($id, 1, $author, $draft->title, $draft->brief, $draft->reference_links);
        $this->record($id, 1, $author, 'submitted');
        $this->notifications->designEvent($id, 1, PortalNotificationStore::DESIGN_BRIEF_READY, $draft->designer_id);

        return $id;
    }

    public function plan(object $draft, int $owner): array
    {
        if ($draft->category_code === null || $draft->designer_id === null || $draft->designer_id === $owner) {
            throw ValidationException::withMessages(['designer_id' => 'Select a category and another Designer.']);
        }

        return $this->planning->estimate($draft->designer_id, $draft->category_code);
    }

    public function target(array $plan, ?string $requested): string
    {
        $earliest = $plan['earliest_date'];
        if ($earliest === null || ($requested !== null && $requested < $earliest)) {
            throw new InfeasibleDesignDeadlineException($earliest);
        }

        return $requested ?? $earliest;
    }

    public function store(int $design, int $version, int $author, string $title, string $brief, ?string $links): void
    {
        DB::table('design_request_briefs')->insert([
            'design_request_id' => $design, 'version' => $version, 'author_id' => $author,
            'title' => $title, 'brief' => $brief, 'reference_links' => $links, 'created_at' => now(),
        ]);
    }

    public function record(int $design, int $version, int $actor, string $kind, ?string $reason = null): void
    {
        DB::table('design_request_events')->insert([
            'design_request_id' => $design, 'brief_version' => $version, 'actor_id' => $actor,
            'kind' => $kind, 'reason' => $reason, 'created_at' => now(),
        ]);
    }

    public function returnBrief(PortalActor $current, int $design, Closure $validate): object
    {
        $row = $this->access->assigned($current, $design, lock: true);
        $input = $validate();
        abort_unless($row->brief_version === (int) $input['brief_version'], 409);
        if ($row->status === DesignRequestStatus::Returned->value) {
            $reason = DB::table('design_request_events')->where([
                'design_request_id' => $design, 'brief_version' => $row->brief_version, 'kind' => 'returned',
            ])->lockForUpdate()->value('reason');
            abort_unless($reason === $input['reason'], 409);

            return $row;
        }
        abort_unless($row->status === DesignRequestStatus::Pending->value, 409);
        DB::table('design_requests')->where('id', $design)->update(['status' => DesignRequestStatus::Returned->value]);
        $this->record($design, $row->brief_version, $row->designer_id, 'returned', $input['reason']);
        $this->notifications->designEvent($design, $row->brief_version, PortalNotificationStore::DESIGN_BRIEF_RETURNED, $row->user_id);

        return $this->access->find($design);
    }

    public function resubmit(PortalActor $current, int $design, Closure $validate): object
    {
        $owner = $this->access->owner($current);
        $row = $this->access->find($design, lock: true);
        abort_unless($row->user_id === $owner, 404);
        $input = $validate($row->mode);
        $version = 1 + (int) $input['brief_version'];
        $links = $input['reference_links'] ?? json_decode($row->reference_links ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $requested = $input['requested_date'] ?? $row->requested_date;
        if ($row->brief_version === $version && in_array($row->status, [DesignRequestStatus::Pending->value, DesignRequestStatus::Queued->value], true)) {
            abort_unless($row->title === $input['title'] && $row->brief === $input['brief'] && $row->requested_date === $requested
                && json_decode($row->reference_links ?? '[]', true, flags: JSON_THROW_ON_ERROR) === $links, 409);

            return $row;
        }
        abort_unless($row->brief_version + 1 === $version && $row->status === DesignRequestStatus::Returned->value, 409);
        $plan = $this->planning->estimate($row->designer_id, $row->category_code);
        $target = $this->target($plan, $requested);
        $this->store($design, $version, $owner, $input['title'], $input['brief'], json_encode($links, JSON_THROW_ON_ERROR));
        DB::table('design_requests')->where('id', $design)->update([
            'status' => DesignRequestStatus::Pending->value, 'brief_version' => $version, 'requested_date' => $requested,
            'target_date' => $target, 'submitted_at' => now(),
        ]);
        $this->record($design, $version, $owner, 'resubmitted');
        $this->notifications->designEvent($design, $version, PortalNotificationStore::DESIGN_BRIEF_READY, $row->designer_id);

        return $this->access->find($design);
    }

    public function estimate(PortalActor $current, int $draft): array
    {
        $owner = $this->access->owner($current);
        $row = $this->draft($draft, $owner);
        abort_if(DB::table('design_requests')->where('draft_id', $draft)->exists(), 409);
        $plan = $this->plan($row, $owner);
        $earliest = $plan['earliest_date'];

        return [
            'earliest_date' => $earliest,
            'manual_feasible' => $row->requested_date === null ? null : $earliest !== null && $row->requested_date >= $earliest,
        ];
    }

    public function submit(PortalActor $current, int $draft, Closure $validate): array
    {
        $owner = $this->access->owner($current);
        $row = $this->draft($draft, $owner);
        $revision = $validate();
        abort_unless($row->revision === $revision, 409);
        $existing = DB::table('design_requests')->where('draft_id', $draft)->value('id');
        if ($existing !== null) {
            return [$this->access->find($existing), false];
        }
        abort_if(DB::table('design_handoffs as handoffs')->join('design_requests as tasks', 'tasks.id', '=', 'handoffs.design_request_id')
            ->join('design_request_drafts as owners', 'owners.id', '=', 'tasks.draft_id')->where('owners.user_id', $owner)
            ->whereNotNull('handoffs.confirmed_at')->whereNull('handoffs.stars')->exists(), 409, 'Rate the completed Design task before submitting a new request.');
        $id = $this->newRequest($row, $owner);

        return [$this->access->find($id), true];
    }

    private function draft(int $id, int $owner): object
    {
        $draft = DB::table('design_request_drafts')->where('user_id', $owner)->find($id);
        abort_if($draft === null, 404);

        return $draft;
    }
}
