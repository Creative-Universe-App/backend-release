<?php

namespace App\Services\Retail;

use App\Services\Portal\PortalAccessState;
use App\Services\Portal\PortalActor;
use Closure;
use Illuminate\Support\Facades\DB;

final class UpdateRetailKvStatus
{
    public function __construct(private RetailKvEvents $events) {}

    public function update(int $task, object $row, int $actor, array $data): string
    {
        $key = strtolower($data['key']);
        $existing = DB::table('retail_kv_events')->where(['task_id' => $task, 'type' => 'status'])->where('details->key', $key)->lockForUpdate()->first();
        $payload = ['status' => $data['status'], 'file_id' => isset($data['file_id']) ? (int) $data['file_id'] : null,
            'occurred_at' => $data['occurred_at'] ?? null, 'note' => $data['note'] ?? null];
        if ($existing !== null) {
            $saved = json_decode($existing->details, true, flags: JSON_THROW_ON_ERROR);
            abort_unless($existing->actor_id === $actor && $saved['payload'] === $payload, 409);

            return $row->status;
        }
        $allowed = match ($row->status) {
            RetailKvStatus::Pending->value => [RetailKvStatus::DraftApproved->value, RetailKvStatus::Cancelled->value],
            RetailKvStatus::DraftApproved->value => [RetailKvStatus::Pending->value, RetailKvStatus::Designing->value, RetailKvStatus::Cancelled->value],
            RetailKvStatus::Designing->value => [RetailKvStatus::DesignApproved->value, RetailKvStatus::Cancelled->value],
            RetailKvStatus::DesignApproved->value => [RetailKvStatus::Designing->value, RetailKvStatus::DesignApproved->value, RetailKvStatus::Sent->value, RetailKvStatus::Cancelled->value],
            default => [],
        };
        abort_unless(in_array($payload['status'], $allowed, true), 409);
        abort_if($row->status === RetailKvStatus::DesignApproved->value && $payload['status'] === RetailKvStatus::Designing->value && ! filled($payload['note']), 422);
        $changes = ['status' => $payload['status'], 'updated_at' => now()];
        if (in_array($payload['status'], [RetailKvStatus::DraftApproved->value, RetailKvStatus::DesignApproved->value, RetailKvStatus::Sent->value], true)) {
            $kind = $payload['status'] === RetailKvStatus::DraftApproved->value ? 'draft' : 'design';
            $file = DB::table('retail_kv_files')->where(['task_id' => $task, 'kind' => $kind])->orderByDesc('version')->lockForUpdate()->first();
            abort_unless($file !== null && $file->id === $payload['file_id'], 409);
            $bytes = base64_decode($file->encoded_contents, true);
            abort_unless($bytes !== false && hash_equals($file->content_hash, hash('sha256', $bytes)), 409, 'The reviewed file failed its integrity check.');
            abort_if($payload['occurred_at'] < $file->created_at || $payload['occurred_at'] > now()->toDateTimeString(), 422);
            if ($payload['status'] === RetailKvStatus::DesignApproved->value) {
                $changes['approved_file_id'] = $file->id;
            }
            if ($payload['status'] === RetailKvStatus::Sent->value) {
                abort_unless($row->approved_file_id === $file->id, 409);
                $approval = DB::table('retail_kv_events')->where(['task_id' => $task, 'type' => 'status'])
                    ->where('details->payload->status', RetailKvStatus::DesignApproved->value)->orderByDesc('id')->lockForUpdate()->first();
                $approvedAt = $approval === null ? null : json_decode($approval->details, true, flags: JSON_THROW_ON_ERROR)['payload']['occurred_at'];
                abort_unless($approvedAt !== null && $payload['occurred_at'] >= $approvedAt, 409);
                $changes['sent_at'] = $payload['occurred_at'];
            }
        }
        DB::table('retail_kv_tasks')->where('id', $task)->update($changes);
        $this->events->record($task, $actor, 'status', ['key' => $key, 'from' => $row->status, 'payload' => $payload]);

        return $payload['status'];
    }

    public function change(PortalActor $current, int $task, Closure $validate): array
    {
        $this->leader($current);
        $row = DB::table('retail_kv_tasks')->where('id', $task)->lockForUpdate()->first();
        abort_if($row === null, 404);
        $data = $validate();

        return ['status' => $this->update($task, $row, $current->user->id, $data)];
    }

    public function changeDeadline(PortalActor $current, int $task, Closure $validate): array
    {
        $this->leader($current);
        $row = DB::table('retail_kv_tasks')->where('id', $task)->lockForUpdate()->first();
        abort_if($row === null, 404);
        abort_if(in_array($row->status, [RetailKvStatus::Sent->value, RetailKvStatus::Cancelled->value], true), 409);
        $data = $validate();
        if ($row->deadline !== $data['deadline']) {
            DB::table('retail_kv_tasks')->where('id', $task)->update(['deadline' => $data['deadline'], 'updated_at' => now()]);
            $this->events->record($task, $current->user->id, 'deadline_changed', ['previous' => $row->deadline, 'current' => $data['deadline'], 'note' => $data['note']]);
        }

        return ['deadline' => $data['deadline']];
    }

    private function leader(PortalActor $current): void
    {
        abort_unless($current->state === PortalAccessState::Completed && $current->isCreativeLeader(), 403);
    }
}
