<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

/**
 * Whether two parts that meet are split into two cuts (audio-only plan §14.5b, J4, cause C5).
 *
 * On audio only there is no picture to show the recording is not broken, so a join that keeps more than
 * {@see self::MINIMUM_GAP} seconds with no voice is cut out. The measure is the join check's
 * ({@see JoinSpeechMeasure}): `dead_both` counts the stretch around the join holding neither a denoised
 * speech run nor a word, so a phrase whisper smeared over the gap (run 241) still counts as dead air.
 * This only decides whether to split. Both edges are then placed by the ordinary word rules.
 *
 * `dead_speech` must be over the gap as well: the stretch with no denoised speech run at all, whatever the words say.
 * A decode that returns no words over a voice is still a complete check, and on its own `dead_both` would read that
 * voice as dead air (review finding 4, 2026-11-23). An audible span no word explains is kept (D23).
 *
 * Evidence that is missing or says a word is cut into never splits: a failed decode or denoise is not silence. The
 * join is read through {@see JoinSpeechEvidence::recordedJoinAt()}, which refuses a check measured on other evidence.
 */
final class JoinSplit
{
    public const float MINIMUM_GAP = 6.0;

    /** @param  array<string, mixed>|null  $join  The join as {@see JoinSpeechEvidence} recorded it */
    public static function splits(?array $join, bool $audioOnly): bool
    {
        if (! $audioOnly || $join === null || ($join['touching'] ?? false) !== true || ($join['evidence'] ?? null) !== 'complete') {
            return false;
        }
        if (($join['end_cuts_in'] ?? true) !== false || ($join['start_cuts_in'] ?? true) !== false || ($join['word_over_end'] ?? true) !== false) {
            return false;
        }

        return is_numeric($join['dead_both'] ?? null) && (float) $join['dead_both'] > self::MINIMUM_GAP
            && is_numeric($join['dead_speech'] ?? null) && (float) $join['dead_speech'] > self::MINIMUM_GAP;
    }

    /**
     * @param  array<string, mixed>|null  $recorded  The run's `join_check` metadata
     * @return array<string, mixed>|null
     */
    public static function recordedAt(?array $recorded, float $cut): ?array
    {
        foreach ($recorded['joins'] ?? [] as $join) {
            if (abs((float) ($join['end'] ?? -1.0) - $cut) < 0.001 && abs((float) ($join['start'] ?? -1.0) - $cut) < 0.001) {
                return $join;
            }
        }

        return null;
    }
}
