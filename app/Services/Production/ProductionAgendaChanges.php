<?php

namespace App\Services\Production;

use App\Services\Portal\PortalAccountAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ProductionAgendaChanges
{
    public const CREW = ['creative_video', 'creative_video_analyst', 'content_creator'];

    public function __construct(private PortalAccountAccess $accounts) {}

    public function schedule(int $actor, array $tasks, int $pic, array $slot): int
    {
        $ids = array_map('intval', $tasks);
        $this->lockCalendar($actor);
        abort_unless($this->accounts->activeAccounts()->where('users.id', $pic)->whereIn('user_roles.role', self::CREW)->exists(), 422);
        $tasks = DB::table('production_requests')->whereIn('id', $ids)->whereNotNull('submitted_at')->orderBy('id')->lockForUpdate()->get();
        abort_unless($tasks->count() === count($ids), 404);
        foreach ($tasks as $task) {
            $ready = $task->kind === 'photo' ? $task->status === 'photo_pending' && $task->moodboard_assignee_id === $pic
                && DB::table('production_photo_moodboards')->where('production_request_id', $task->id)->latest('version')->value('decision') === 'approved'
                : $task->kind === 'video' && $task->status === 'preproduction' && $task->approved_brief_version === $task->brief_version
                && DB::table('video_assignment_events')->where(['production_request_id' => $task->id, 'stage' => 'shooting', 'brief_version' => $task->brief_version])->latest('id')->value('user_id') === $pic;
            abort_unless($ready, 409, 'A linked task is not ready for this PIC.');
        }
        abort_if(DB::table('production_agenda_tasks as links')->join('production_agendas as agendas', 'agendas.id', '=', 'links.agenda_id')
            ->whereIn('links.task_id', $ids)->where('agendas.status', 'scheduled')->exists(), 409);
        $this->checkConflict($slot, $pic);
        $id = DB::table('production_agendas')->insertGetId($slot + ['pic' => $pic, 'created_by' => $actor]);
        DB::table('production_agenda_tasks')->insert(array_map(fn (int $task): array => ['agenda_id' => $id, 'task_id' => $task], $ids));

        return $id;
    }

    public function reschedule(int $actor, int $agenda, int $revision, string $reason, array $slot): int
    {
        $this->lockCalendar($actor);
        $old = $this->scheduled($agenda, $revision);
        $this->checkConflict($slot, $old->pic, $agenda);

        return $this->recordChange($old, $actor, 'rescheduled', $reason, $slot);
    }

    public function cancel(int $actor, int $agenda, int $revision, string $reason): void
    {
        $this->lockCalendar($actor);
        $this->recordChange($this->scheduled($agenda, $revision), $actor, 'cancelled', $reason, ['status' => 'cancelled']);
    }

    private function lockCalendar(int $actor): void
    {
        // Development writes are serialized by SQLite before checking overlaps.
        DB::table('users')->where('id', $actor)->update(['id' => $actor]);
    }

    private function checkConflict(array $slot, int $pic, ?int $ignore = null): void
    {
        $conflict = DB::table('production_agendas')->where('status', 'scheduled')->where('date', $slot['date'])
            ->where('starts_at', '<', $slot['ends_at'])->where('ends_at', '>', $slot['starts_at'])
            ->when($ignore !== null, fn (Builder $query) => $query->where('id', '!=', $ignore))
            ->where(fn (Builder $query) => $query->where('pic', $pic)->orWhereRaw('LOWER(location) = LOWER(?)', [$slot['location']])
                ->when($slot['talent'] !== null, fn (Builder $query) => $query->orWhereRaw('LOWER(talent) = LOWER(?)', [$slot['talent']])))->exists();
        abort_if($conflict, 409, 'A scheduled session already uses this PIC, location, or talent.');
    }

    public function agenda(int $id, bool $lock = false): object
    {
        $session = DB::table('production_agendas')->where('id', $id)->when($lock, fn (Builder $query) => $query->lockForUpdate())->first();
        abort_if($session === null, 404);

        return $session;
    }

    private function scheduled(int $id, int $revision): object
    {
        $session = $this->agenda($id, lock: true);
        abort_unless($session->status === 'scheduled' && $session->revision === $revision, 409);

        return $session;
    }

    private function recordChange(object $old, int $actor, string $action, string $reason, array $changes): int
    {
        $revision = $old->revision + 1;
        DB::table('production_agenda_events')->insert(['agenda_id' => $old->id, 'actor_id' => $actor,
            'revision' => $revision, 'action' => $action, 'reason' => $reason, 'previous' => json_encode($old, JSON_THROW_ON_ERROR), 'created_at' => now()]);
        DB::table('production_agendas')->where('id', $old->id)->update($changes + ['revision' => $revision]);

        return $revision;
    }
}
