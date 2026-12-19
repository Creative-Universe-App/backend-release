<?php

namespace App\Services\Design;

use App\Services\Portal\PortalAccountAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DesignPlanning
{
    private const RESERVED_STATUSES = ['queued', 'working', 'paused', 'spv_revision', 'minor_queued'];

    public function __construct(private DesignCapacity $capacity, private PortalAccountAccess $accounts) {}

    public function estimate(int $designer, string $category, ?int $request = null, bool $reserving = false, ?array $accepted = null): array
    {
        $calendar = config('app.development_design_calendar');
        abort_unless(is_array($calendar) && is_array($calendar['categories'] ?? null) && is_array($calendar['holidays'] ?? null), 503, 'Design planning is not configured.');
        $unavailable = $calendar['unavailable'][$designer] ?? [];
        abort_unless(is_array($unavailable), 503, 'The Designer calendar is not configured.');
        $policy = $this->policy($calendar['categories'][$category] ?? null);
        if ($policy === null || ! in_array($designer, $policy['designers'], true)
            || ! $this->accounts->activeAccounts()->where('users.id', $designer)->whereIn('user_roles.role', DesignRequestAccess::DESIGNER_ROLES)->exists()) {
            throw ValidationException::withMessages(['designer_id' => 'The Designer or category is unavailable.']);
        }
        $policy = ($accepted ?? []) + $policy;

        $now = CarbonImmutable::now('Asia/Jakarta');
        $start = $now->startOfDay();
        $submitted = $request === null ? null : DB::table('design_requests')->where('id', $request)
            ->when($reserving, fn (Builder $query) => $query->lockForUpdate())->value('submitted_at');
        $pendingMinutes = 0;
        $pending = DB::table('design_requests')->where('designer_id', $designer)->where('status', 'pending')
            ->when($request !== null, fn (Builder $query) => $query->where('id', '!=', $request))
            ->when($reserving, fn (Builder $query) => $query->lockForUpdate())->get(['id', 'category_code', 'submitted_at']);
        foreach ($pending as $row) {
            $other = $this->policy($calendar['categories'][$row->category_code] ?? null);
            abort_if($other === null, 409, 'A pending brief is missing its category policy.');
            $earlier = $submitted === null || [$row->submitted_at, $row->id] < [$submitted, $request];
            if ($other['quadrant'] < $policy['quadrant'] || ($other['quadrant'] === $policy['quadrant'] && $earlier)) {
                $pendingMinutes += $other['minutes'];
            }
        }
        $slots = $this->capacity->projectWorkSlots($start, fn (CarbonImmutable $day): int => $this->capacity->remainingMinutes(
            $day, $this->capacity->shiftStart($day, $now), $calendar['holidays'], $unavailable,
        ), $this->booked($designer, $start->toDateString(), $reserving), $pendingMinutes, $policy['minutes']);

        return ['earliest_date' => array_key_last($slots), 'slots' => $slots, 'policy' => $policy];
    }

    public function revisionSlots(int $designer, int $minutes, bool $canSplit): array
    {
        $calendar = config('app.development_design_calendar');
        $holidays = $calendar['holidays'] ?? null;
        $unavailable = $calendar['unavailable'][$designer] ?? [];
        abort_unless(is_array($holidays) && is_array($unavailable), 503, 'Design planning is not configured.');
        $now = CarbonImmutable::now('Asia/Jakarta');
        $start = $now->startOfDay();

        return $this->capacity->projectWorkSlots($start, fn (CarbonImmutable $day): int => $this->capacity->remainingMinutes(
            $day, $this->capacity->shiftStart($day, $now), $holidays, $unavailable,
        ), $this->booked($designer, $start->toDateString(), lock: true), 0, $minutes, $canSplit);
    }

    public function lockDesigner(int $designer): void
    {
        DB::table('users')->where('id', $designer)->lockForUpdate()->value('id');
    }

    private function booked(int $designer, string $start, bool $lock): array
    {
        $initial = DB::table('design_request_allocations as slots')
            ->join('design_requests as requests', 'requests.id', '=', 'slots.design_request_id')
            ->whereNull('requests.first_delivered_at');
        $revisions = DB::table('design_revision_allocations as slots')
            ->join('design_revision_work as revisions', 'revisions.id', '=', 'slots.revision_id')
            ->join('design_requests as requests', 'requests.id', '=', 'revisions.design_request_id')
            ->whereNull('revisions.resolved_output_version');
        $booked = [];
        foreach ([$initial, $revisions] as $source) {
            $rows = $source->where('requests.designer_id', $designer)->where('slots.work_date', '>=', $start)
                ->whereIn('requests.status', self::RESERVED_STATUSES)
                ->when($lock, fn (Builder $query) => $query->lockForUpdate())->get(['slots.work_date', 'slots.minutes']);
            foreach ($rows as $row) {
                $booked[$row->work_date] = ($booked[$row->work_date] ?? 0) + $row->minutes;
            }
        }

        foreach (DB::table('design_milestone_allocations')->where('designer_id', $designer)->where('work_date', '>=', $start)
            ->whereNull('released_at')->when($lock, fn (Builder $query) => $query->lockForUpdate())->get(['work_date', 'minutes']) as $row) {
            $booked[$row->work_date] = ($booked[$row->work_date] ?? 0) + $row->minutes;
        }

        return $booked;
    }

    public function dueAt(int $designer, int $minutes, CarbonImmutable $started): CarbonImmutable
    {
        $calendar = config('app.development_design_calendar');
        $holidays = $calendar['holidays'] ?? null;
        $unavailable = $calendar['unavailable'][$designer] ?? [];
        abort_unless(is_array($holidays) && is_array($unavailable), 503, 'Design planning is not configured.');
        $now = $started->setTimezone('Asia/Jakarta');
        $first = $now->startOfDay();
        $slots = $this->capacity->projectWorkSlots($first, fn (CarbonImmutable $day): int => $this->capacity->remainingMinutes(
            $day, $this->capacity->shiftStart($day, $now), $holidays, $unavailable,
        ), [], 0, $minutes);
        abort_if($slots === [], 409, 'The SLA exceeds the configured planning horizon.');
        $last = CarbonImmutable::parse(array_key_last($slots), 'Asia/Jakarta');

        return $this->capacity->shiftStart($last, $now)->addMinutes(end($slots) + 60)->utc();
    }

    private function policy(mixed $value): ?array
    {
        if (! is_array($value) || ! is_int($value['minutes'] ?? null) || $value['minutes'] < 1
            || ! in_array($value['quadrant'] ?? null, [1, 2, 3, 4], true)
            || ! is_int($value['revisions'] ?? null) || $value['revisions'] < 0 || $value['revisions'] > 255
            || ! is_array($value['designers'] ?? null)) {
            return null;
        }

        return $value;
    }
}
