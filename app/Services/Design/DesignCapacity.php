<?php

namespace App\Services\Design;

use Carbon\CarbonImmutable;

final class DesignCapacity
{
    public function dayMinutes(CarbonImmutable $day, array $holidays, array $unavailable): int
    {
        $date = $day->toDateString();
        if ($day->isSunday() || in_array($date, $holidays, true) || in_array($date, $unavailable, true)) {
            return 0;
        }

        return $day->isSaturday() ? 300 : 420;
    }

    public function shiftStart(CarbonImmutable $day, CarbonImmutable $now): CarbonImmutable
    {
        return $now->max($day->setHour(8));
    }

    public function remainingMinutes(CarbonImmutable $day, CarbonImmutable $start, array $holidays, array $unavailable): int
    {
        $daily = $this->dayMinutes($day, $holidays, $unavailable);
        $end = $day->setHour($day->isSaturday() ? 14 : 16);

        // Break timing is flexible. Reserve the full break while actual break time is unavailable.
        return max(0, min($daily, (int) floor($start->diffInMinutes($end)) - 60));
    }

    /** @return array<string, int> */
    public function projectWorkSlots(CarbonImmutable $start, callable $capacity, array $booked, int $pendingMinutes, int $minutes, bool $canSplit = true): array
    {
        $slots = [];
        for ($offset = 0; $offset < 90; $offset++) {
            $day = $start->addDays($offset);
            $date = $day->toDateString();
            $available = max(0, $capacity($day) - ($booked[$date] ?? 0));
            $ahead = min($available, $pendingMinutes);
            $pendingMinutes -= $ahead;
            $free = $available - $ahead;
            $take = $canSplit || $free >= $minutes ? min($free, $minutes) : 0;
            if ($take > 0) {
                $slots[$date] = $take;
                $minutes -= $take;
            }
            if ($minutes === 0) {
                return $slots;
            }
        }

        return [];
    }
}
