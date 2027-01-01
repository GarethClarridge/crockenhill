<?php

declare(strict_types=1);

namespace App\Services\ChurchService\SectionPublication;

use App\Models\ServiceSection;
use App\Services\ChurchService\Structure\DeadFeedInsideSection;
use App\Services\Media\Audio\AudioTimeline;
use App\Services\Media\Audio\RmsAnalysisService;

/**
 * A song the recording never captured: its section is only the announcement.
 *
 * With no music, the recording can end or go digitally silent just after the announcement.
 * A long dropout inside the section can also cover the singing. The classifier may still
 * hear a few seconds of music where the feed cuts out or returns (1138, 1198, 32792).
 *
 * Measured 2026-11-04 (`storage/scratch/item7/`): of the 24 timed song sections with no music
 * window, 14 meet this, and every one is the leader announcing the hymn ("Let's stand and sing").
 * 11 end within 5.1 s of the recording's end; 1377 §4781 and 18423 §335933/§335939 run into 123 to
 * 219 s of digital zero. The other 10 are kept and still held by the no-music rule, among them
 * unaccompanied singing the classifier hears as no music (1252, 1352, 1138), which only a dead
 * stretch after the section rules out.
 */
final class UnrecordedSong
{
    /** The longest gap measured is 5.1 s (1142); no song is sung in 10. */
    public const float RECORDING_END_SECONDS = 10.0;

    /** A run of zeros begins a fraction of a second either side of the edge E14 placed on it. */
    private const float EDGE_TOLERANCE_SECONDS = 1.0;

    /** One sustained dropout, not a sum of interruptions to a recorded performance. */
    private const float MUTED_SHARE = 0.75;

    private const float MINIMUM_MUTED_SECONDS = 60.0;

    /** At most three five-second windows, as at the edges of 1138 §2124. */
    private const float MAXIMUM_MUSIC_SECONDS = 15.0;

    public function __construct(
        private readonly SongSectionWithoutMusic $sectionWithoutMusic,
        private readonly DeadFeedInsideSection $deadFeed,
        private readonly RmsAnalysisService $rmsAnalysisService,
    ) {}

    /**
     * Why the song was never recorded, or null when it may have been or cannot be judged.
     *
     * @return array{reason: 'recording_ends'|'feed_muted', detail: string}|null
     */
    public function observe(ServiceSection $section): ?array
    {
        $log = $section->processingLog;
        $timeline = $this->timeline($log->storedAudioTimelineContents());
        $music = $this->sectionWithoutMusic->observe($section, $timeline);
        $start = (float) $section->start_time;
        $end = (float) $section->end_time;
        $duration = $end - $start;

        if ($timeline === null || $music === null) {
            return null;
        }

        if (! $music['risk'] && ($duration < self::MINIMUM_MUTED_SECONDS || $timeline->musicShare($start, $end) * $duration > self::MAXIMUM_MUSIC_SECONDS)) {
            return null;
        }

        $rmsLog = $log->storedRmsLogContents();
        $samples = $rmsLog === null ? [] : $this->rmsAnalysisService->extractRmsData($rmsLog);

        if ($samples === []) {
            return null;
        }

        $recordingEnd = $samples[array_key_last($samples)]['time'];

        if ($music['risk'] && $recordingEnd - $end <= self::RECORDING_END_SECONDS) {
            return ['reason' => 'recording_ends', 'detail' => sprintf(
                'No music is heard in this song section, and the recording ends %.1f s after it: the song was never recorded.',
                max(0.0, $recordingEnd - $end),
            )];
        }

        foreach ($this->deadFeed->dropoutRuns($samples) as [$from, $to]) {
            $overlap = min($end, $to) - max($start, $from);
            if ($overlap >= self::MINIMUM_MUTED_SECONDS && $overlap >= self::MUTED_SHARE * $duration) {
                return ['reason' => 'feed_muted', 'detail' => sprintf(
                    'The feed was muted for %.1f of %.1f seconds in the song section (%.1f–%.1f s).',
                    $overlap, $duration, max($start, $from), min($end, $to),
                )];
            }
        }

        if (! $music['risk']) {
            return null;
        }

        foreach ($this->deadFeed->digitalZeroRuns($samples) as [$from, $to]) {
            if (abs($from - $end) <= self::EDGE_TOLERANCE_SECONDS) {
                return ['reason' => 'feed_muted', 'detail' => sprintf(
                    'No music is heard in this song section, and the feed carried no samples for %.0f s after it (%.1f–%.1f s): the song was sung while the recording was muted.',
                    $to - $from,
                    $from,
                    $to,
                )];
            }
        }

        return null;
    }

    private function timeline(?string $contents): ?AudioTimeline
    {
        if ($contents === null) {
            return null;
        }

        try {
            return AudioTimeline::fromJson($contents);
        } catch (\UnexpectedValueException) {
            return null;
        }
    }
}
