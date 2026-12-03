<?php

declare(strict_types=1);

namespace App\Services\ChurchService\Structure;

use App\Services\Media\Audio\AudioTimeline;

/**
 * What sound lies in the stretches inside a service that no section holds (D25, audio-only plan
 * §14.5c A2). Observational only: it is recorded on the run and never holds one or fails validation.
 *
 * A gap's words count as speech only where a transcript cue and a classifier window intersect, and
 * overlapping cues are counted once. Buckets, in the order they are decided:
 * `missing_evidence` (no timeline), `words_and_speech`, `speech_without_words` (D23: unobservable by
 * text), `music_only`, `silence`. Gaps shorter than {@see InteriorSpeechCoverage::MINIMUM_SECONDS}
 * are not gaps.
 *
 * @phpstan-type Gap array{start: float, end: float, seconds: float, bucket: string, words_speech_seconds: float, speech_without_words_seconds: float, music_seconds: float, text: string}
 */
final class InteriorSpeechAudit
{
    public const array BUCKETS = ['words_and_speech', 'speech_without_words', 'music_only', 'missing_evidence', 'silence'];

    /**
     * @param  list<array{0: float, 1: float}>  $spans  The run's section spans
     * @param  list<array<string, mixed>>  $cues
     * @return array{interior: array{from: float, to: float}|null, gaps: list<Gap>, buckets: array<string, int>}
     */
    public function audit(array $spans, array $cues, ?AudioTimeline $timeline): array
    {
        $buckets = array_fill_keys(self::BUCKETS, 0);
        $union = InteriorSpeechCoverage::mergeSpans($spans);

        if ($union === []) {
            return ['interior' => null, 'gaps' => [], 'buckets' => $buckets];
        }

        $interior = ['from' => $union[0][0], 'to' => $union[count($union) - 1][1]];
        $gaps = [];

        foreach (InteriorSpeechCoverage::subtract([[$interior['from'], $interior['to']]], $union) as [$start, $end]) {
            if ($end - $start < InteriorSpeechCoverage::MINIMUM_SECONDS) {
                continue;
            }

            $gap = $this->gap($start, $end, $cues, $timeline);
            $buckets[$gap['bucket']]++;
            $gaps[] = $gap;
        }

        return ['interior' => $interior, 'gaps' => $gaps, 'buckets' => $buckets];
    }

    /**
     * @param  list<array<string, mixed>>  $cues
     * @return Gap
     */
    private function gap(float $start, float $end, array $cues, ?AudioTimeline $timeline): array
    {
        $spoken = [];
        $text = [];

        foreach ($cues as $cue) {
            $from = max($start, (float) ($cue['start'] ?? 0.0));
            $to = min($end, (float) ($cue['end'] ?? $from));

            if ($to > $from) {
                $spoken[] = [$from, $to];

                // With a timeline, only text the classifier hears speech under: a sung line is not what was said.
                if ($to - $from >= 0.5 && (! $timeline instanceof AudioTimeline || $timeline->speechShare($from, $to) > 0.0)) {
                    $text[] = trim((string) ($cue['text'] ?? ''));
                }
            }
        }

        $spoken = InteriorSpeechCoverage::mergeSpans($spoken);
        $unspoken = InteriorSpeechCoverage::subtract([[$start, $end]], $spoken);
        $wordsSpeech = 0.0;
        $noWords = 0.0;
        $music = 0.0;

        if ($timeline instanceof AudioTimeline) {
            foreach ($spoken as [$from, $to]) {
                $wordsSpeech += ($to - $from) * $timeline->speechShare($from, $to);
            }

            foreach ($unspoken as [$from, $to]) {
                $noWords += ($to - $from) * $timeline->speechShare($from, $to);
            }

            $music = ($end - $start) * $timeline->musicShare($start, $end);
        }

        $bucket = match (true) {
            ! $timeline instanceof AudioTimeline => 'missing_evidence',
            $wordsSpeech >= InteriorSpeechCoverage::MINIMUM_SECONDS => 'words_and_speech',
            $noWords >= InteriorSpeechCoverage::MINIMUM_SECONDS => 'speech_without_words',
            $music >= InteriorSpeechCoverage::MINIMUM_SECONDS => 'music_only',
            default => 'silence',
        };

        return [
            'start' => $start,
            'end' => $end,
            'seconds' => round($end - $start, 2),
            'bucket' => $bucket,
            'words_speech_seconds' => round($wordsSpeech, 2),
            'speech_without_words_seconds' => round($noWords, 2),
            'music_seconds' => round($music, 2),
            'text' => implode(' ', array_filter($text, static fn (string $piece): bool => $piece !== '')),
        ];
    }
}
