<?php

namespace App\Services\Portal;

final class PortalNameCorrection
{
    public function matchesFormatting(string $reference, string $candidate): bool
    {
        $normalize = fn (string $name) => preg_replace('/[\p{Z}\p{P}\s]+/u', '', mb_strtolower($name));
        $normalized = $normalize($reference);

        $corrected = $normalize($candidate);
        if (! is_string($normalized) || ! is_string($corrected) || $normalized === '') {
            return false;
        }
        if ($normalized === $corrected) {
            return true;
        }
        $before = mb_str_split($normalized);
        $after = mb_str_split($corrected);
        if (count($before) !== count($after)) {
            return false;
        }
        $mismatches = array_keys(array_filter($before, fn (string $letter, int $i) => $letter !== $after[$i], ARRAY_FILTER_USE_BOTH));
        if (count($mismatches) !== 2) {
            return false;
        }
        [$left, $right] = $mismatches;

        return $right === $left + 1 && $before[$left] === $after[$right] && $before[$right] === $after[$left]
            && preg_match('/^\p{L}\p{L}$/u', $before[$left].$before[$right]) === 1;
    }
}
