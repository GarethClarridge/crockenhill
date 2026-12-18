<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Whether an ID3 artist tag names no person (video plan §4.1f W12 step 5).
 *
 * Archive recordings carry track codes and titles in the artist field. Trusting them made
 * "081A" and "The Gospel Of John" confirmed speakers, which then poisoned every consumer of
 * confirmed names. The names and patterns live in `media-processing.preacher`.
 */
final class NonPersonPreacherName
{
    public static function matches(string $tag): bool
    {
        $normalised = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $tag)));

        if ($normalised === '') {
            return false;
        }

        /** @var list<string> $names */
        $names = config('media-processing.preacher.non_person_names', []);

        if (in_array($normalised, $names, true)) {
            return true;
        }

        /** @var list<string> $patterns */
        $patterns = config('media-processing.preacher.non_person_patterns', []);

        foreach ($patterns as $pattern) {
            if (preg_match($pattern.'i', $normalised) === 1) {
                return true;
            }
        }

        return false;
    }
}
