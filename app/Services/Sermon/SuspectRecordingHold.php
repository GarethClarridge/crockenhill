<?php

declare(strict_types=1);

namespace App\Services\Sermon;

use App\Models\Sermon;
use Illuminate\Support\Facades\DB;

/**
 * The hold a wrong-recording check raises for the operator (video plan W19). It withdraws nothing:
 * audio, preacher, cuts and publication are untouched.
 *
 * The hold is the marker already used for sermons 194 and 291, `recording_metadata.suspect_recording`,
 * with `needs_preacher_review` set so the sermon shows in the admin review filter. Each check keeps
 * its own entry under `checks`, so two checks never overwrite each other, and the hand-written `note`
 * is left alone. The admin recording review acknowledges the displayed recording checks.
 * The entry and its acknowledgement stay as the record until the check changes or is lifted.
 */
class SuspectRecordingHold
{
    public const string KEY = 'suspect_recording';

    /**
     * Raise this check's hold, or refresh it when its evidence changed.
     *
     * @param  array<string, mixed>  $evidence  carries a `key` that changes when the evidence does
     * @return bool whether anything was written
     */
    public function raise(Sermon $sermon, string $check, array $evidence): bool
    {
        $metadata = $sermon->recording_metadata ?? [];
        $suspect = is_array($metadata[self::KEY] ?? null) ? $metadata[self::KEY] : [];
        $checks = is_array($suspect['checks'] ?? null) ? $suspect['checks'] : [];
        $existing = is_array($checks[$check] ?? null) ? $checks[$check] : null;

        if ($existing !== null && ($existing['key'] ?? null) === ($evidence['key'] ?? null)) {
            return false;
        }

        $checks[$check] = [
            ...$evidence,
            'raised_at' => $existing['raised_at'] ?? now()->toIso8601String(),
            'review_already_set' => $existing['review_already_set'] ?? (bool) $sermon->needs_preacher_review,
        ];
        $metadata[self::KEY] = [...$suspect, 'checks' => $checks];

        $sermon->forceFill(['needs_preacher_review' => true, 'recording_metadata' => $metadata])->save();

        return true;
    }

    /**
     * Withdraw this check's hold. The review flag goes too only when this check set it and nothing
     * else holds the sermon.
     *
     * @return bool whether anything was written
     */
    public function lift(Sermon $sermon, string $check): bool
    {
        $metadata = $sermon->recording_metadata ?? [];
        $suspect = is_array($metadata[self::KEY] ?? null) ? $metadata[self::KEY] : [];
        $checks = is_array($suspect['checks'] ?? null) ? $suspect['checks'] : [];

        if (! array_key_exists($check, $checks)) {
            return false;
        }

        $reviewWasAlreadySet = (bool) ($checks[$check]['review_already_set'] ?? true);
        unset($checks[$check]);

        $others = $checks !== [] || isset($suspect['note']);

        if ($checks === []) {
            unset($suspect['checks']);
        } else {
            $suspect['checks'] = $checks;
        }

        if ($suspect === []) {
            unset($metadata[self::KEY]);
        } else {
            $metadata[self::KEY] = $suspect;
        }

        $attributes = ['recording_metadata' => $metadata === [] ? null : $metadata];

        if (! $others && ! $reviewWasAlreadySet) {
            $attributes['needs_preacher_review'] = false;
        }

        $sermon->forceFill($attributes)->save();

        return true;
    }

    /**
     * Whether this check currently holds the sermon.
     */
    public function holds(Sermon $sermon, string $check): bool
    {
        return isset($sermon->recording_metadata[self::KEY]['checks'][$check]);
    }

    /** @return array<string, string> Evidence identifiers for the checks shown to the operator. */
    public function evidence(Sermon $sermon): array
    {
        $checks = $sermon->recording_metadata[self::KEY]['checks'] ?? [];
        $evidence = [];

        foreach ($checks as $check => $entry) {
            if (is_array($entry)) {
                $evidence[$check] = hash('sha256', serialize([
                    $entry['key'] ?? null, $entry['raised_at'] ?? null,
                    $sermon->asset_disk, $sermon->audio_file_path, $sermon->video_file_path,
                ]));
            }
        }

        return $evidence;
    }

    /** @param array<string, string> $reviewedEvidence */
    public function acknowledge(Sermon $sermon, int $userId, array $reviewedEvidence): bool
    {
        if ($reviewedEvidence === []) {
            return false;
        }

        return DB::transaction(function () use ($sermon, $userId, $reviewedEvidence): bool {
            $locked = Sermon::query()->lockForUpdate()->findOrFail($sermon->id);
            $metadata = $locked->recording_metadata ?? [];
            $current = $this->evidence($locked);

            if ($current !== $reviewedEvidence) {
                return false;
            }

            foreach ($current as $check => $evidence) {
                $metadata[self::KEY]['checks'][$check]['acknowledgement'] = [
                    'evidence' => $evidence,
                    'user_id' => $userId,
                    'at' => now()->toIso8601String(),
                ];
            }

            $locked->forceFill(['recording_metadata' => $metadata])->save();

            return true;
        });
    }

    /** @return list<string> */
    public function unreviewedChecks(Sermon $sermon): array
    {
        $checks = $sermon->recording_metadata[self::KEY]['checks'] ?? [];

        return array_keys(array_filter(
            $this->evidence($sermon),
            static fn (string $evidence, string $check): bool => ($checks[$check]['acknowledgement']['evidence'] ?? null) !== $evidence,
            ARRAY_FILTER_USE_BOTH,
        ));
    }
}
