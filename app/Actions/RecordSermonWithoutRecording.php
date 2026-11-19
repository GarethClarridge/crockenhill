<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\NoRecordingReason;
use App\Enums\PreacherSource;
use App\Enums\RecordingAvailability;
use App\Enums\SermonPublicationState;
use App\Enums\SermonService;
use App\Enums\TalkType;
use App\Models\Sermon;
use App\Services\Sermon\SermonSlugGenerator;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Keep a confirmed sermon's record when it has no usable recording (audio-only plan R2, §4.8).
 *
 * Operator, 2026-11-17: "Even if we don't have a usable recording, the record of the sermon is
 * still valuable, even if just in making the gap in the series visible." Weekly and historic alike.
 *
 * Create-or-link, and idempotent: the sermon already recorded for the date and service is linked
 * rather than duplicated. **A sermon with playable media is never withdrawn here**: the caller has
 * found one recording unusable, not every recording, and the playable one stays as it is. Each
 * fact the record is made from names where it came from, so a disputed fact can wait for review
 * (P8/P9) instead of being taken as settled.
 *
 * New records are quarantined: the release, or the operator, decides when they become public.
 */
class RecordSermonWithoutRecording
{
    /** The facts a record can be made from. */
    public const FACTS = ['title', 'speaker', 'scripture_reference', 'series'];

    public function __construct(
        private readonly SermonSlugGenerator $slugs,
    ) {}

    /**
     * @param  array<string, array{value: string, source: string}>  $facts  keyed by {@see self::FACTS}
     * @return Sermon|null the sermon kept without a recording, or null when one with playable media stands
     */
    public function __invoke(
        CarbonInterface $date,
        SermonService $service,
        NoRecordingReason $reason,
        array $facts,
        ?int $historicImportOperationId = null,
    ): ?Sermon {
        $facts = array_intersect_key($facts, array_flip(self::FACTS));

        return DB::transaction(function () use ($date, $service, $reason, $facts, $historicImportOperationId): ?Sermon {
            $existing = Sermon::query()
                ->whereDate('date', $date->toDateString())
                ->where('service', $service)
                ->where('content_type', TalkType::Sermon)
                ->lockForUpdate()
                ->first();

            if ($existing instanceof Sermon && filled($existing->audio_file_path) && ! $existing->hasNoRecording()) {
                return null;
            }

            $sermon = $existing ?? new Sermon([
                'date' => $date->toDateString(),
                'service' => $service,
                'content_type' => TalkType::Sermon,
                'title' => $facts['title']['value'] ?? 'Sermon',
                // Naming is not settled here (P3/P8): an ID3 name is taken as one is for any
                // upload, anything else waits for review, as the "Visiting Speaker" default does.
                'preacher' => $facts['speaker']['value'] ?? 'Visiting Speaker',
                'preacher_source' => ($facts['speaker']['source'] ?? null) === 'id3' ? PreacherSource::Id3 : PreacherSource::Default,
                'needs_preacher_review' => ($facts['speaker']['source'] ?? null) !== 'id3',
                'reference' => $facts['scripture_reference']['value'] ?? null,
                'series' => $facts['series']['value'] ?? null,
            ]);

            if (! $sermon->exists) {
                $sermon->slug = $this->slugs->generate(($facts['title']['value'] ?? 'sermon').' '.$date->toDateString());
                $sermon->publication_state = SermonPublicationState::Quarantined;
                $sermon->historic_import_operation_id = $historicImportOperationId;
            }

            $sermon->forceFill([
                'recording_availability' => RecordingAvailability::NoRecording,
                'recording_metadata' => [
                    ...($sermon->recording_metadata ?? []),
                    'no_recording' => [
                        'reason' => $reason->value,
                        'recorded_at' => now()->toIso8601String(),
                        'fact_sources' => array_map(static fn (array $fact): string => $fact['source'], $facts),
                    ],
                ],
            ])->save();

            return $sermon;
        });
    }
}
