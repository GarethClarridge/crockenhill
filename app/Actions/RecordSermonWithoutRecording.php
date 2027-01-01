<?php

declare(strict_types=1);

namespace App\Actions;

use App\Console\Commands\RecordSermonWithoutRecordingCommand;
use App\Enums\NoRecordingReason;
use App\Enums\PreacherSource;
use App\Enums\RecordingAvailability;
use App\Enums\SermonPublicationState;
use App\Enums\SermonService;
use App\Enums\TalkType;
use App\Models\Sermon;
use App\Models\SpeakerEmbedding;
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
 * rather than duplicated. Where the occasion holds more than one sermon (a paired tape) the caller
 * names the survivor; a second candidate is never guessed between (review finding 15, 2026-11-23).
 *
 * **A sermon with playable media is never withdrawn here**: the caller has found one recording
 * unusable, not every recording, and the playable one stays as it is. The one exception is an
 * operator's confirmation ({@see RecordSermonWithoutRecordingCommand}), which
 * has checked its evidence against the sermon's own file first; the path is then kept as
 * provenance and the column cleared, so nothing serves it, and any voice embedding is deleted. Each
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

    /** @return array{disk: string, audio: ?string, video: ?string} */
    public static function recordingAssets(Sermon $sermon): array
    {
        return [
            'disk' => $sermon->assetDisk((string) config('media-processing.storage.sermon_disk', 'local')),
            'audio' => $sermon->audio_file_path,
            'video' => $sermon->video_file_path,
        ];
    }

    /**
     * @param  array<string, array{value: string, source: string}>  $facts  keyed by {@see self::FACTS}
     * @param  int|null  $sermonId  the surviving sermon, which must be one of the occasion's
     * @param  array<string, mixed>|null  $confirmedUnplayable  the operator's checked confirmation that the sermon's own file is gone or unusable
     * @return Sermon|null the sermon kept without a recording, or null when one with playable media stands
     *
     * @throws \RuntimeException when the occasion holds more than one sermon and none is named, or the named one is not the occasion's
     */
    public function __invoke(
        CarbonInterface $date,
        SermonService $service,
        NoRecordingReason $reason,
        array $facts,
        ?int $historicImportOperationId = null,
        ?int $sermonId = null,
        ?array $confirmedUnplayable = null,
    ): ?Sermon {
        $facts = array_intersect_key($facts, array_flip(self::FACTS));

        return DB::transaction(function () use ($date, $service, $reason, $facts, $historicImportOperationId, $sermonId, $confirmedUnplayable): ?Sermon {
            $candidates = Sermon::query()
                ->whereDate('date', $date->toDateString())
                ->where('service', $service)
                ->where('content_type', TalkType::Sermon)
                ->lockForUpdate()
                ->orderBy('id')
                ->get();

            if ($sermonId !== null) {
                $existing = $candidates->firstWhere('id', $sermonId)
                    ?? throw new \RuntimeException("Sermon {$sermonId} is not a sermon of {$date->toDateString()} {$service->value}.");
            } elseif ($candidates->count() > 1) {
                throw new \RuntimeException("{$date->toDateString()} {$service->value} holds {$candidates->count()} sermons; name the surviving sermon.");
            } else {
                $existing = $candidates->first();
            }

            if ($confirmedUnplayable !== null
                && (! $existing instanceof Sermon || ($confirmedUnplayable['assets'] ?? null) !== self::recordingAssets($existing))) {
                throw new \RuntimeException('The sermon recording changed after it was checked. Check the current recording before confirming again.');
            }

            if ($existing instanceof Sermon && (filled($existing->audio_file_path) || filled($existing->video_file_path))
                && ! $existing->hasNoRecording() && $confirmedUnplayable === null) {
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

            $withdrawn = $confirmedUnplayable !== null && filled($sermon->audio_file_path) ? (string) $sermon->audio_file_path : null;

            $withdrawnVideo = $confirmedUnplayable !== null && filled($sermon->video_file_path) ? (string) $sermon->video_file_path : null;

            $sermon->forceFill([
                'recording_availability' => RecordingAvailability::NoRecording,
                ...($withdrawn === null ? [] : ['audio_file_path' => null]),
                ...($withdrawnVideo === null ? [] : ['video_file_path' => null]),
                'recording_metadata' => [
                    ...($sermon->recording_metadata ?? []),
                    // Another silent copy does not undo what a person confirmed about an earlier file.
                    'no_recording' => [...($sermon->recording_metadata['no_recording'] ?? []), ...array_filter([
                        'reason' => $reason->value,
                        'recorded_at' => now()->toIso8601String(),
                        'fact_sources' => array_map(static fn (array $fact): string => $fact['source'], $facts),
                        'previous_audio_file_path' => $withdrawn,
                        'previous_video_file_path' => $withdrawnVideo,
                        'confirmed' => $confirmedUnplayable,
                    ], static fn (mixed $value): bool => $value !== null)],
                ],
            ])->save();

            // A voice measured from a withdrawn file is not evidence of who speaks on this sermon.
            if ($withdrawn !== null || $withdrawnVideo !== null) {
                SpeakerEmbedding::query()->where('sermon_id', $sermon->id)->delete();
            }

            return $sermon;
        });
    }
}
