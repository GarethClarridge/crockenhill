<?php

declare(strict_types=1);

namespace App\Services\ChurchService\SectionPublication;

use App\Data\ChurchServiceTranscript;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\ChurchService\Structure\InteriorSpeechCoverage;
use App\Support\PublicationCandidate;

/**
 * Compare what the two cuts include, independently of the section bounds or approval.
 *
 * @phpstan-type Change array{direction: string, start: float, end: float, words: list<string>, uncertain: bool}
 */
final readonly class TalkSpeechChange
{
    public function __construct(private OutputEdgeWordTimings $timings) {}

    /**
     * @param  array<string, mixed>  $released
     * @param  array<string, mixed>  $candidate
     * @return array{reason: ?string, changes: list<Change>}
     */
    public function assess(MediaProcessingLog $run, array $released, array $candidate, ?ChurchServiceTranscript $transcript): array
    {
        if (! $run->processing_id || ($released['processing_id'] ?? null) !== $run->processing_id
            || ($candidate['processing_id'] ?? null) !== $run->processing_id) {
            return ['reason' => 'unverified_run', 'changes' => []];
        }

        $before = $this->spans($released['segments'] ?? null);
        $after = $this->spans($candidate['segments'] ?? null);
        if ($before === [] || $after === []) {
            return ['reason' => 'invalid_segments', 'changes' => []];
        }

        if ($before === $after) {
            return ['reason' => null, 'changes' => []];
        }

        $coverage = [];
        $heard = [];
        foreach ($this->timings->bankedWindows($run, spokenOnly: true) as $window) {
            if (! is_finite($window['start']) || ! is_finite($window['end']) || $window['start'] >= $window['end']) {
                continue;
            }
            $coverage[] = [$window['start'], $window['end']];
            foreach ($window['words'] as $word) {
                $heard[] = $word;
            }
        }
        $coverage = InteriorSpeechCoverage::mergeSpans($coverage);
        usort($heard, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        $changes = [];
        $reason = null;
        foreach (['lost' => InteriorSpeechCoverage::subtract($before, $after), 'gained' => InteriorSpeechCoverage::subtract($after, $before)] as $direction => $pieces) {
            foreach ($pieces as [$start, $end]) {
                $words = [];
                foreach ($heard as $word) {
                    if ($word['start'] < $end && $word['end'] > $start) {
                        $words[] = trim($word['word']);
                    }
                }

                $uncertain = $transcript === null || $transcript->isEmpty() || $end > $transcript->duration
                    || InteriorSpeechCoverage::subtract([[$start, $end]], $coverage) !== []
                    || array_any($transcript->unobservableWindows, static fn (array $gap): bool => $gap['start'] < $end && $gap['end'] > $start)
                    || ($words === [] && array_any($transcript->cues, static fn (array $cue): bool => $cue['start'] < $end && $cue['end'] > $start));

                if ($words !== []) {
                    $reason = 'speech_changed';
                } elseif ($uncertain) {
                    $reason ??= 'uncertain_speech';
                }
                $changes[] = compact('direction', 'start', 'end', 'words', 'uncertain');
            }
        }

        return ['reason' => $reason, 'changes' => $changes];
    }

    /** @return list<array{float, float}> */
    private function spans(mixed $segments): array
    {
        $spans = [];
        $previousEnd = 0.0;
        foreach (PublicationCandidate::canonicalSegments($segments) as $segment) {
            $start = $segment['start_time'];
            $end = $segment['end_time'];
            if (! is_finite($start) || ! is_finite($end) || $start < $previousEnd || $end <= $start) {
                return [];
            }
            $spans[] = [$start, $end];
            $previousEnd = $end;
        }

        return InteriorSpeechCoverage::mergeSpans($spans);
    }
}
