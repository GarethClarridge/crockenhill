<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\ServiceSectionMetadata;
use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\ServiceSectionAudioFingerprint;
use App\Services\ChurchService\SectionPublication\SongPublicationHandler;
use App\Services\ChurchService\SectionPublication\UnrecordedSongReview;
use App\Services\Media\Audio\LoudnessEnvelope;
use App\Services\Media\Audio\PlayedRecordingMatcher;
use App\Support\PlayedRecordingPartners;
use Illuminate\Support\Facades\DB;

/**
 * Mark the song sections of a run that play a recording another song section also plays (register
 * S18: a played recording makes no clip).
 *
 * In 2022-24 a recorded hymn playlist was played while the livestream was paused, and during the
 * 2020-21 singing ban recordings were the service's songs; the pipeline cut and published both as
 * congregational singing. Titles and order cannot find them: the songs vary and the list is not
 * known. A recording replayed has the same loudness at one offset, so each song section keeps a
 * fingerprint read from its run's RMS log, and is compared with every other song section
 * ({@see PlayedRecordingMatcher}). Both sections of a match are marked under {@see self::METADATA_KEY};
 * the mark keeps the section's title in the order of service and stops its clip
 * ({@see SongPublicationHandler::isEligible()}).
 *
 * A recording played only once is not found, and need not be (operator 11-27). Runs filed under
 * one church service, and superseded runs, are the same recording processed twice, not a replay,
 * so they are never partners; two sections of one run are, when they do not overlap.
 *
 * Derived, not a verdict: each run raises the mark while a match stands and lifts it once the audio
 * no longer matches, and partners that no longer exist are dropped.
 */
class MarkPlayedRecordingSongs
{
    public const string METADATA_KEY = 'played_recording';

    public function __construct(
        private readonly LoudnessEnvelope $loudness,
        private readonly PlayedRecordingMatcher $matcher,
        private readonly UnrecordedSongReview $review,
    ) {}

    /**
     * @return array{marked: array<int, list<int>>} each of this run's marked sections, with its partners
     */
    public function __invoke(MediaProcessingLog $run): array
    {
        $this->dropVanishedPartners();

        if ($run->superseded_at !== null || $run->superseded_by_processing_log_id !== null) {
            return ['marked' => []];
        }

        $rmsLog = $run->storedRmsLogContents();

        if ($rmsLog === null || ! is_string($run->rms_log_path)) {
            return ['marked' => []];
        }

        $sections = ServiceSection::query()->with('processingLog')
            ->where('media_processing_log_id', $run->id)
            ->where('section_type', ServiceSectionType::Song)
            ->orderBy('start_time')
            ->get();

        $rmsLogHash = hash('sha256', $rmsLog);
        $fingerprints = [];
        foreach ($sections as $section) {
            $fingerprints[$section->id] = $this->fingerprint($section, $run->rms_log_path, $rmsLog, $rmsLogHash);
        }

        $marked = [];
        foreach ($sections as $section) {
            $partners = $this->partners($section, $run, $fingerprints[$section->id]);
            $this->apply($section, $partners);

            if ($partners !== []) {
                $marked[$section->id] = $partners;
            }
        }

        return ['marked' => $marked];
    }

    private function fingerprint(ServiceSection $section, string $rmsLogPath, string $rmsLog, string $rmsLogHash): ServiceSectionAudioFingerprint
    {
        $existing = ServiceSectionAudioFingerprint::query()->where('service_section_id', $section->id)->first();
        $start = (float) $section->start_time;
        $end = (float) $section->end_time;

        if ($existing !== null
            && $existing->version === LoudnessEnvelope::VERSION
            && $existing->rms_log_path === $rmsLogPath
            && $existing->rms_log_sha256 === $rmsLogHash
            && abs($existing->start_time - $start) < 0.001
            && abs($existing->end_time - $end) < 0.001) {
            return $existing;
        }

        return ServiceSectionAudioFingerprint::query()->updateOrCreate(
            ['service_section_id' => $section->id],
            [
                'version' => LoudnessEnvelope::VERSION,
                'rms_log_path' => $rmsLogPath,
                'rms_log_sha256' => $rmsLogHash,
                'start_time' => $start,
                'end_time' => $end,
                'envelope' => $this->loudness->fromRmsLog($rmsLog, $start, $end),
            ],
        );
    }

    /**
     * @return list<int>
     */
    private function partners(ServiceSection $section, MediaProcessingLog $run, ServiceSectionAudioFingerprint $fingerprint): array
    {
        $candidates = ServiceSectionAudioFingerprint::query()
            ->join('service_sections', 'service_sections.id', '=', 'service_section_audio_fingerprints.service_section_id')
            ->join('media_processing_logs', 'media_processing_logs.id', '=', 'service_sections.media_processing_log_id')
            ->where('service_sections.section_type', ServiceSectionType::Song->value)
            ->where('service_sections.id', '!=', $section->id)
            ->whereNull('media_processing_logs.superseded_at')
            ->whereNull('media_processing_logs.superseded_by_processing_log_id')
            ->where('service_section_audio_fingerprints.version', LoudnessEnvelope::VERSION)
            ->where(function ($query) use ($run, $section): void {
                $query->where('service_sections.media_processing_log_id', $run->id)
                    ->where(function ($apart) use ($section): void {
                        $apart->where('service_sections.end_time', '<=', $section->start_time)
                            ->orWhere('service_sections.start_time', '>=', $section->end_time);
                    });

                $query->orWhere(function ($other) use ($run): void {
                    $other->where('service_sections.media_processing_log_id', '!=', $run->id);

                    if ($run->church_service_id !== null) {
                        $other->where(function ($service) use ($run): void {
                            $service->whereNull('media_processing_logs.church_service_id')
                                ->orWhere('media_processing_logs.church_service_id', '!=', $run->church_service_id);
                        });
                    }
                });
            })
            ->select(['service_section_audio_fingerprints.service_section_id', 'service_section_audio_fingerprints.envelope']);

        $partners = [];
        foreach ($candidates->cursor() as $candidate) {
            if ($this->matcher->match($fingerprint->envelope, (string) $candidate->envelope) !== null) {
                $partners[] = (int) $candidate->service_section_id;
            }
        }

        sort($partners);

        return $partners;
    }

    /**
     * @param  list<int>  $partners
     */
    private function apply(ServiceSection $section, array $partners): void
    {
        $matched = PlayedRecordingPartners::byLocalIds($partners);
        $previous = $section->playedRecordingPartnerKeys();
        $resolved = PlayedRecordingPartners::resolve($previous);
        $measuredIds = ServiceSectionAudioFingerprint::query()
            ->whereIn('service_section_id', array_column($resolved, 'id'))
            ->where('version', LoudnessEnvelope::VERSION)
            ->pluck('service_section_id')->all();
        $disproved = array_filter(
            array_diff_key($resolved, $matched),
            static fn (ServiceSection $former): bool => in_array($former->id, $measuredIds, true),
        );

        $this->changePartners($section, add: array_keys($matched), remove: array_keys($disproved));
        $sectionKey = PlayedRecordingPartners::key($section);
        foreach ($matched as $partner) {
            $this->changePartners($partner, add: [$sectionKey]);
        }

        foreach ($disproved as $former) {
            $this->changePartners($former, remove: [$sectionKey]);
        }
    }

    /** @param list<string> $add
     * @param  list<string>  $remove
     */
    private function changePartners(ServiceSection $section, array $add = [], array $remove = []): void
    {
        DB::transaction(function () use ($section, $add, $remove): void {
            $locked = ServiceSection::query()->lockForUpdate()->find($section->id);
            if ($locked instanceof ServiceSection) {
                $this->write($locked, [...array_diff($locked->playedRecordingPartnerKeys(), $remove), ...$add]);
            }
        });
    }

    private function dropVanishedPartners(): void
    {
        $marked = ServiceSection::query()->whereNotNull('metadata->'.self::METADATA_KEY)->get();
        if ($marked->isEmpty()) {
            return;
        }

        $legacyIds = array_values($marked->flatMap(static fn (ServiceSection $section): array => $section->legacyPlayedRecordingPartnerIds())->unique()->all());
        $legacyKeys = [];
        foreach (PlayedRecordingPartners::byLocalIds($legacyIds) as $key => $partner) {
            $legacyKeys[$partner->id] = $key;
        }

        $allKeys = array_values($marked->flatMap(static fn (ServiceSection $section): array => $section->playedRecordingPartnerKeys())
            ->merge(array_values($legacyKeys))->unique()->all());
        $available = PlayedRecordingPartners::resolve($allKeys);
        $knownRuns = MediaProcessingLog::query()->whereIn('processing_id', PlayedRecordingPartners::runKeys($allKeys))
            ->pluck('processing_id')->all();

        foreach ($marked as $section) {
            $keys = $section->playedRecordingPartnerKeys();
            $legacy = array_values(array_intersect_key($legacyKeys, array_flip($section->legacyPlayedRecordingPartnerIds())));
            $remove = array_filter(array_diff($keys, array_keys($available)), static fn (string $key): bool => in_array(
                explode('|', $key, 2)[0], $knownRuns, true,
            ));
            $add = array_values(array_intersect($legacy, array_keys($available)));

            if ($remove !== [] || $section->legacyPlayedRecordingPartnerIds() !== []) {
                $this->changePartners($section, add: $add, remove: array_values($remove));
            }
        }
    }

    /** @param array<int, string> $partners */
    private function write(ServiceSection $section, array $partners): void
    {
        $partners = array_values(array_unique($partners));
        sort($partners);

        if ($partners === $section->playedRecordingPartnerKeys() && $section->legacyPlayedRecordingPartnerIds() === []) {
            return;
        }

        $metadata = $section->metadata?->toArray() ?? [];

        if ($partners === []) {
            unset($metadata[self::METADATA_KEY]);
        } else {
            $metadata[self::METADATA_KEY] = ['partner_keys' => $partners];
        }

        $section->forceFill(['metadata' => ServiceSectionMetadata::fromArray($metadata)])->save();

        if ($partners !== []) {
            $settled = $this->review->updatesFor($section);

            if ($settled !== []) {
                $section->forceFill($settled)->save();
            }
        }
    }
}
