<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\ServiceSection;
use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SpokenEnds\SentenceStop;

/**
 * Replay only. Recover one dropped final word where a cue and two timed sequences
 * agree, leaving the editorial tail to SpokenEndTail. The planner excludes joins,
 * named closing lines and answered sentence checks before calling this rule.
 *
 * @phpstan-type Word array{start: float, end: float, word: string}
 */
final class SpokenEndCandidate extends SentenceStop
{
    /** @var list<array{time: float, placed: float, decision: string}> */
    public array $assessments = [];

    public function onTo(OutputEdgeEvidence $evidence, array $cues, array $words, float $original, array $decision): array
    {
        $baseline = parent::onTo($evidence, $cues, $words, $original, $decision);
        $cut = (float) $decision['time'];
        $before = $decision['word_before'] ?? null;
        $last = $decision['word_after'] ?? null;
        $keep = function (string $reason) use ($baseline, $cut): array {
            $this->assessments[] = ['time' => $cut, 'placed' => (float) $baseline['time'], 'decision' => $reason];

            return $baseline;
        };
        if ($baseline !== $decision || isset($decision['candidate_anchors']) || $cut < $original || ! is_array($before) || ! is_array($last)) {
            return $keep('prior_placement');
        }
        $text = DecodedWords::normalize($last['word']);
        if ($text === 'amen' || DecodedWords::normalize($before['word']) === 'amen' || in_array($text, ['let', 'let s', 'please', 'shall'], true)) {
            return $keep('possible_handover');
        }
        if ($text === '' || DecodedWords::endsSentence($before['word']) || ! DecodedWords::endsSentence($last['word']) || $last['start'] < $cut) {
            return $keep('no_single_word_completion');
        }
        $at = array_find_key($words, static fn (array $word): bool => self::matches($word, $last));
        if ($at === null || ! isset($words[$at - 1], $words[$at + 1]) || ! self::matches($before, $words[$at - 1])) {
            return $keep('missing_neighbours');
        }
        $next = $words[$at + 1];
        $phrase = ' '.DecodedWords::normalize($before['word']).' '.$text;
        if (! array_any($cues, static fn (array $cue): bool => $cue['start'] <= $before['start'] && $cue['end'] >= $last['end']
            && DecodedWords::endsSentence($cue['text']) && str_ends_with(' '.DecodedWords::normalize($cue['text']), $phrase)
            && ! preg_match('/[.!?]\s+\S+$/u', trim($cue['text'])))) {
            return $keep('cue_disagrees');
        }
        $confirmed = false;
        $from = $last['start'];
        $to = $last['end'];
        $latest = $to;
        $until = $next['start'];
        foreach ($evidence->decodedWindows() as $window) {
            $other = $window['words'];
            if ($window['end'] <= $before['start'] || $window['start'] >= $next['end'] || $other === $words) {
                continue;
            }
            foreach ($other as $i => $anchor) {
                if (! self::matches($before, $anchor) || ! isset($other[$i + 1])) {
                    continue;
                }
                $ending = $other[$i + 1];
                if (DecodedWords::endsSentence($anchor['word']) || ! self::matches($last, $ending) || ! DecodedWords::endsSentence($ending['word'])
                    || (isset($other[$i + 2]) && ! self::matches($next, $other[$i + 2]))) {
                    return $keep('conflicting_decode');
                }
                if (! isset($other[$i + 2]) || ($ending['start'] === $last['start'] && $ending['end'] === $last['end'])) {
                    continue;
                }
                $confirmed = true;
                $from = max($from, $ending['start']);
                $to = min($to, $ending['end']);
                $latest = max($latest, $ending['end']);
                $until = min($until, $other[$i + 2]['start']);
            }
        }
        if (! $confirmed || $to <= $from) {
            return $keep('no_aligned_decode');
        }
        if ($evidence->sections()->contains(static fn (ServiceSection $section): bool => (float) $section->start_time >= $original && (float) $section->start_time < $until)) {
            return $keep('adjacent_item');
        }
        $timeline = $evidence->timeline();
        $levels = $evidence->levels();
        if ($timeline === null || $levels === null || $until > $timeline->audioSeconds || $until <= $latest
            || $timeline->musicShare($cut, $until) > 0 || $timeline->speechShare($from, $to) <= 0) {
            return $keep('unconfirmed_speech');
        }
        $heard = false;
        $quiet = null;
        foreach ($levels->between($from, $until) as $sample) {
            if (! is_finite($sample['rms']) || $levels->isDeadFeed($sample['rms'])) {
                return $keep('missing_level');
            }
            if ($sample['rms'] >= $levels->threshold) {
                if ($quiet !== null && $sample['time'] < $until) {
                    return $keep('competing_sound');
                }
                $heard = $heard || $sample['time'] <= $to;
            } elseif ($heard && $sample['time'] >= $latest) {
                $quiet ??= $sample['time'];
            }
        }
        if ($quiet === null || $quiet >= $until) {
            return $keep('no_separation');
        }

        $this->assessments[] = ['time' => $cut, 'placed' => $quiet, 'decision' => 'aligned_ending'];

        return [...$decision, 'time' => $quiet, 'word_before' => $last, 'word_after' => $next,
            'chosen_pause' => ['start' => $quiet, 'end' => $until], 'continued_sentence' => ['from' => $cut, 'source' => 'aligned_ending']];
    }

    /**
     * @param  Word  $a
     * @param  Word  $b
     */
    private static function matches(array $a, array $b): bool
    {
        $text = DecodedWords::normalize($a['word']);

        return $text !== '' && $text === DecodedWords::normalize($b['word'])
            && max($a['start'], $b['start']) < min($a['end'], $b['end']);
    }
}
