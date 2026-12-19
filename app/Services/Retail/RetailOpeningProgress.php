<?php

namespace App\Services\Retail;

use Illuminate\Support\Collection;

final class RetailOpeningProgress
{
    public static function calculate(Collection $stages, object $opening, string $today): array
    {
        $required = $stages->filter(fn ($stage) => $stage->required && $stage->status !== 'not_applicable');
        $progress = $required->isEmpty() ? null : (int) floor(100 * $required->where('status', 'complete')->count() / $required->count());

        return [
            'progress' => $progress,
            'in_progress' => $progress !== 100 && $stages->whereIn('status', ['active', 'complete'])->isNotEmpty(),
            'overdue' => $opening->status !== 'cancelled' && (($opening->actual === null && $opening->scheduled !== null && $opening->scheduled < $today)
                || $stages->contains(fn ($stage) => $stage->due !== null && $stage->due < $today && ! in_array($stage->status, ['complete', 'not_applicable'], true))),
        ];
    }
}
