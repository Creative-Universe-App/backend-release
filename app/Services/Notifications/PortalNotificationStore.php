<?php

namespace App\Services\Notifications;

use App\Services\Portal\CreativeRoleGroups;
use App\Services\Portal\PortalAccountAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PortalNotificationStore
{
    public const APPLICATION_SUBMITTED = 'creative_application_submitted';

    public const APPLICATION_APPROVED = 'creative_application_approved';

    public const LOGIN_TICKET_ASSIGNED = 'login_ticket_assigned';

    public const DIRECT_MESSAGE = 'direct_message';

    public const DESIGN_MESSAGE = 'design_message';

    public const DESIGN_BRIEF_READY = 'design_brief_ready';

    public const DESIGN_BRIEF_RETURNED = 'design_brief_returned';

    public const DESIGN_BRIEF_ACCEPTED = 'design_brief_accepted';

    public const DESIGN_OUTPUT_READY = 'design_output_ready';

    public const DESIGN_OUTPUT_DECIDED = 'design_output_decided';

    public const DESIGN_CANCELLED = 'design_cancelled';

    public const DESIGN_CANCELLATION_REJECTED = 'design_cancellation_rejected';

    public const DESIGN_ASSIGNMENT_REVIEW_REQUIRED = 'design_assignment_review_required';

    public const PRODUCTION_ASSIGNMENT_REVIEW_REQUIRED = 'production_assignment_review_required';

    public const RETAIL_KV_UPDATED = 'retail_kv_updated';

    public const SUPPORT_UPDATED = 'support_updated';

    public function __construct(private PortalAccountAccess $access) {}

    public function recipientQuery(array $current, bool $includeDismissed = false): Builder
    {
        abort_unless($current['state'] === 'completed', 403);

        return DB::table('notification_recipients')->where('notification_recipients.user_id', $current['user']->id)
            ->when(! $includeDismissed, fn (Builder $query) => $query->whereNull('dismissed_at'));
    }

    public function applicationSubmitted(int $applicant): void
    {
        $reviewers = DB::table('user_roles')->where('access_enabled', true)->whereIn('role', CreativeRoleGroups::CREATIVE_LEADERS)
            ->get(['user_id', 'role'])->filter(fn (object $entry) => $this->access->hasCreativeMembership($entry->user_id, $entry->role)
                && $this->access->restriction($entry->user_id) === null)->pluck('user_id')->all();
        $this->publish("onboarding:submitted:$applicant", self::APPLICATION_SUBMITTED, (string) $applicant, $reviewers);
    }

    public function applicationApproved(int $applicant): void
    {
        $this->publish("onboarding:approved:$applicant", self::APPLICATION_APPROVED, (string) $applicant, [$applicant]);
    }

    public function loginTicketAssigned(string $reference, string $action, int $assignee): void
    {
        $this->publish("login-ticket:$reference:$action", self::LOGIN_TICKET_ASSIGNED, $reference, [$assignee]);
    }

    public function message(int $message, int $conversation, int $recipient, bool $signal, string $type): void
    {
        $event = $type === 'design' ? self::DESIGN_MESSAGE : self::DIRECT_MESSAGE;
        $this->publish("$type-message:$message", $event, (string) $conversation, [$recipient], $signal);
    }

    public function designEvent(int $design, int $version, string $type, int|array $recipients): void
    {
        $this->publish("design:$design:$version:$type", $type, (string) $design, (array) $recipients);
    }

    public function designAssignmentReview(int $design, int $transition, array $managers): void
    {
        $this->publish("design:$design:assignment-review:$transition", self::DESIGN_ASSIGNMENT_REVIEW_REQUIRED, (string) $design, $managers);
    }

    public function productionAssignmentReview(int $production, int $transition, array $managers): void
    {
        $this->publish("production:$production:assignment-review:$transition", self::PRODUCTION_ASSIGNMENT_REVIEW_REQUIRED, (string) $production, $managers);
    }

    public function retailEvent(int $task, int $event, array $recipients): void
    {
        $this->publish("retail:$task:event:$event", self::RETAIL_KV_UPDATED, (string) $task, $recipients);
    }

    public function supportEvent(int $ticket, int $event, int|array $recipient): void
    {
        $this->publish("support:$ticket:event:$event", self::SUPPORT_UPDATED, (string) $ticket, (array) $recipient);
    }

    private function publish(string $key, string $type, string $target, array $recipients, bool $signal = true): void
    {
        if ($recipients === []) {
            return;
        }
        DB::transaction(function () use ($key, $type, $target, $recipients, $signal): void {
            $events = DB::table('notifications');
            if ($events->insertOrIgnore(['event_key' => $key, 'type' => $type, 'target' => $target, 'created_at' => now()]) !== 1) {
                return;
            }
            $event = $events->where('event_key', $key)->value('id');
            $members = array_map(
                fn (int $user) => ['notification_id' => $event, 'user_id' => $user],
                array_values(array_unique($recipients)),
            );
            DB::table('notification_recipients')->insert($members);
            if ($signal) {
                $available = now();
                DB::table('notification_broadcast_deliveries')->insert(array_map(
                    fn (array $member) => $member + ['available_at' => $available],
                    $members,
                ));
            }
        }, 3);
    }
}
