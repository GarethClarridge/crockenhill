<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\ExtractSermon;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\AudioSpanPair;
use InvalidArgumentException;

/**
 * The last edits to a sermon's planned spans before {@see ExtractSermon} cuts them: the ending comes back from digital
 * padding, then an opening on long near-silence moves up to the voice. The spans this returns are the ones a listener hears.
 *
 * Both edits record what they measured on the run.
 */
class TrimPlannedSermon
{
    public function __construct(
        private readonly FlagSermonRunsIntoRecordingEnd $recordingEnd,
        private readonly TrimSermonLeadingQuiet $leadingQuiet,
    ) {}

    /**
     * @param  list<array{start_time: float, end_time: float}>  $segments  The plan's spans, in cut order
     * @param  list<array{start_time: float, end_time: float}>|null  $audioSegments  The plan's own MP3 spans (J4b), if it has any
     * @param  bool  $withVideo  The output has a picture, so a seam between parts that meet stays whole
     * @param  list<array{interval: array{0: float, 1: float}, section_id: int}>  $unresolved  The plan's `unresolved_intervals`. The
     *                                                                                         ending may still leave one: past the last sound there is only digital padding
     * @return array{segments: list<array{start_time: float, end_time: float}>, audio_segments: list<array{start_time: float, end_time: float}>|null} `audio_segments` is null when the MP3 is cut with the video
     *
     * @throws InvalidArgumentException When the MP3's spans are not the video's less gaps between parts that meet
     */
    public function __invoke(MediaProcessingLog $run, array $segments, ?array $audioSegments, bool $withVideo, array $unresolved = []): array
    {
        $planned = $segments;
        $last = array_key_last($segments);

        // R1: a sermon running into digital padding is cut at its last sound, and its ending judged.
        $endsAtLastSound = ($this->recordingEnd)($run, $segments);

        if ($endsAtLastSound !== null && $last !== null) {
            $segments[$last] = ['start_time' => $segments[$last]['start_time'], 'end_time' => $endsAtLastSound];
        }

        // A cut that opens on many near-silent seconds starts just ahead of the voice; on video a seam stays whole.
        foreach ($this->leadingQuiet->forSpans($run, $segments, keepTouchingStarts: $withVideo, untranscribed: array_column($unresolved, 'interval')) as $index => $startsAtVoice) {
            $segments[$index] = ['start_time' => $startsAtVoice, 'end_time' => $segments[$index]['end_time']];
        }

        return ['segments' => $segments, 'audio_segments' => $this->audioFollowing($segments, $planned, $audioSegments)];
    }

    /**
     * The MP3's spans when they differ from the video's (J4b), after the same edits the video's list took.
     *
     * Every MP3 edge that was the video's edge as planned follows that edge wherever R1 or the quiet trim moved it; an
     * edge J4 split stays where it was placed. Copying only the two outer edges left a moved inner start behind
     * (review finding 5, 2026-11-23). A pair that is not the video's list less gaps between parts that meet is refused.
     *
     * @param  list<array{start_time: float, end_time: float}>  $video
     * @param  list<array{start_time: float, end_time: float}>  $planned  The video's spans before the edits
     * @param  list<array{start_time: float, end_time: float}>|null  $audio
     * @return list<array{start_time: float, end_time: float}>|null
     */
    private function audioFollowing(array $video, array $planned, ?array $audio): ?array
    {
        if ($audio === null || $audio === []) {
            return null;
        }

        $follow = static fn (float $edge, string $key, int $index): float => isset($planned[$index], $video[$index])
            && abs($edge - (float) $planned[$index][$key]) < 0.001 ? (float) $video[$index][$key] : $edge;
        $audio = array_map(static fn (array $span, int $index): array => [
            'start_time' => $follow((float) $span['start_time'], 'start_time', $index),
            'end_time' => $follow((float) $span['end_time'], 'end_time', $index),
        ], $audio, array_keys($audio));

        $audio = AudioSpanPair::guarded($video, $audio);

        return AudioSpanPair::differs($video, $audio) ? $audio : null;
    }
}
