<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SentenceStart;
use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\ChurchService\OutputEdges\WordEdges\SmearedStart;

/**
 * Replay only. When the lead-in puts the cut inside a sentence's first word, look for that
 * sentence between the same two timed neighbours in another decode. A pause after the first
 * word can then be kept without declaring it a change of speaker.
 *
 * @phpstan-type Word array{start: float, end: float, word: string}
 */
final class SpokenStartCandidate extends SmearedStart
{
    /** @var list<array{time: float, onset: float|null, placed: float, decision: string}> */
    public array $assessments = [];

    public function whereTheSpeechBegins(OutputEdgeEvidence $evidence, array $words, array $result, float $time, float $floor): array
    {
        if ($result['kind'] !== 'kept') {
            return $result;
        }

        $baseline = parent::whereTheSpeechBegins($evidence, $words, $result, $time, $floor);
        foreach ($words as $index => $first) {
            $previous = $words[$index - 1] ?? null;
            $next = $words[$index + 1] ?? null;
            if ($first['start'] >= $time || $first['end'] <= $time || $previous === null || $next === null
                || ! DecodedWords::endsSentence($previous['word']) || DecodedWords::endsSentence($first['word'])) {
                continue;
            }
            $this->assessments[] = ['time' => $time, 'onset' => null, 'placed' => $baseline['time'], 'decision' => 'uncertain_opening'];
            $levels = $evidence->levels();
            if ($levels === null) {
                return $baseline;
            }
            $onset = null;
            $limit = max($previous['end'], $floor);
            foreach ($evidence->decodedWindows() as $window) {
                $other = $window['words'];
                if ($other === $words || $window['end'] <= $previous['start'] || $window['start'] >= $next['end']) {
                    continue;
                }
                foreach ($other as $i => $anchor) {
                    if (! self::matches($previous, $anchor) || ! isset($other[$i + 2])) {
                        continue;
                    }
                    $opening = $other[$i + 1];
                    if (! DecodedWords::endsSentence($anchor['word']) || ! self::matches($next, $other[$i + 2])
                        || ! self::matches($first, $opening) || DecodedWords::endsSentence($opening['word'])) {
                        return $baseline;
                    }
                    if ($opening === $first) {
                        continue;
                    }
                    $limit = max($limit, $anchor['end']);
                    $heard = self::onset($levels, $limit, $opening);
                    if ($heard === null || $heard >= $time || ($onset !== null && $onset !== $heard)) {
                        return $baseline;
                    }
                    $onset = $heard;
                }
            }

            if ($onset === null) {
                return $baseline;
            }

            $placed = max($limit, $onset - EdgeTimings::FIRST_WORD_LEAD);
            $this->assessments[array_key_last($this->assessments)] = ['time' => $time, 'onset' => $onset, 'placed' => $placed, 'decision' => 'aligned_opening'];

            return SentenceStart::sentenceStartResult('moved', $placed, $previous, $first, 'aligned_opening');
        }

        $this->assessments[] = ['time' => $time, 'onset' => null, 'placed' => $baseline['time'], 'decision' => self::context($evidence, $time)];

        return $baseline;
    }

    /**
     * Other kept starts may be inside a phrase in a different window. Report the words
     * straddling the cut without choosing ownership. Identical copies get no extra vote.
     */
    private static function context(OutputEdgeEvidence $evidence, float $time): string
    {
        $pairs = [];
        foreach ($evidence->decodedWindows() as $window) {
            if ($window['start'] > $time || $window['end'] < $time) {
                continue;
            }
            $words = $window['words'];
            foreach ($words as $i => $after) {
                if ($after['end'] <= $time) {
                    continue;
                }
                $before = $words[$i - 1] ?? null;
                if ($before !== null) {
                    $pair = [DecodedWords::normalize($before['word']), DecodedWords::normalize($after['word'])];
                    if (! in_array('', $pair, true)) {
                        $pairs[implode('|', $pair).'|'.(int) DecodedWords::endsSentence($before['word'])] = DecodedWords::endsSentence($before['word']);
                    }
                }
                break;
            }
        }

        return match (count($pairs)) {
            0 => 'no_straddling_pair',
            1 => reset($pairs) ? 'sentence_break' : 'within_phrase',
            default => 'conflicting_pairs',
        };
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

    /** @param Word $opening */
    private static function onset(SoundLevels $levels, float $limit, array $opening): ?float
    {
        $quiet = false;
        foreach ($levels->between($limit, $opening['end']) as $sample) {
            if (! is_finite($sample['rms']) || $levels->isDeadFeed($sample['rms'])) {
                return null;
            }
            if ($sample['rms'] < $levels->threshold) {
                $quiet = true;
            } elseif ($quiet) {
                return $sample['time'] >= $opening['start'] ? $sample['time'] : null;
            }
        }

        return null;
    }
}
