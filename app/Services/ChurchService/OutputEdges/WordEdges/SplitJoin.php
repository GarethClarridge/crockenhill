<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\WordEdges;

use App\Exceptions\OutputEdgeTimingsMissing;
use App\Services\ChurchService\AudioSpanPair;
use App\Services\ChurchService\JoinSplit;
use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;

/** A join between two parts of an audio-only sermon that is cut out, not played through (J4). */
class SplitJoin
{
    /** How far before the denoised stretch's first speech a split join's start may be cut. */
    private const SPLIT_START_MARGIN = 1.0;

    /**
     * Where one edge of a split join (J4) goes: in the pause around the cut that the join check's banked words show,
     * with the decoder's smear taken out of them. An end sits {@see EdgeTimings::SPOKEN_END_TAIL} after the last heard word
     * (at most half the pause), a start {@see EdgeTimings::FIRST_WORD_LEAD} before the first (the smeared word's own
     * {@see EdgeTimings::SMEARED_WORD_SECONDS}). Null where the words were never banked, and the ordinary rules then place the edge.
     *
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array<string, mixed>|null, word_after: array<string, mixed>|null}|null
     */
    public function place(OutputEdgeEvidence $evidence, float $cut, string $edge): ?array
    {
        $banked = $evidence->wordsAroundJoin($cut);
        if ($banked === null || $banked === []) {
            return null;
        }
        $join = $evidence->recordedJoinAt($cut);

        return $this->splitEdgeFrom($banked, $evidence->joinWindow($cut), $join, $cut, $edge);
    }

    /**
     * {@see self::place()} from the banked words, the stretch they cover and the join as the check recorded it.
     *
     * @param  list<array{start: float, end: float, word: string}>  $banked
     * @param  array{start: float, end: float}  $window
     * @param  array<string, mixed>|null  $join
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array<string, mixed>|null, word_after: array<string, mixed>|null}|null
     */
    public function splitEdgeFrom(array $banked, array $window, ?array $join, float $cut, string $edge): ?array
    {
        $words = DecodedWords::withoutSmear($banked, $banked);
        $pause = array_find(DecodedWords::pauses($words, $window), static fn (array $pause): bool => $pause['start'] <= $cut + 0.001 && $pause['end'] >= $cut - 0.001);
        if ($pause === null) {
            return null;
        }
        if ($edge === 'end') {
            $from = max((float) ($pause['word_before']['end'] ?? $pause['start']), (float) $pause['start']);
            $time = $from + min(EdgeTimings::SPOKEN_END_TAIL, max(0.0, ((float) $pause['end'] - $from) / 2));
        } else {
            $lead = ($pause['word_after']['smeared'] ?? false) ? EdgeTimings::SMEARED_WORD_SECONDS : EdgeTimings::FIRST_WORD_LEAD;
            $time = max((float) $pause['start'], (float) ($pause['word_after']['start'] ?? $pause['end']) - $lead);
            // A phrase smeared over the whole gap keeps early word times even once retimed (241's "Tell me if I'm right"
            // sat 10 s early): the denoised stretch says where speech resumes, and the start is never earlier than a
            // second before it. It only bounds the start; the word rules still place it.
            if (is_numeric($join['dead_start'] ?? null)) {
                $time = max($time, $cut + (float) $join['dead_start'] - self::SPLIT_START_MARGIN);
            }
        }

        return ['time' => round($time, 3), 'chosen_pause' => ['start' => (float) $pause['start'], 'end' => (float) $pause['end']],
            'word_before' => $pause['word_before'], 'word_after' => $pause['word_after']];
    }

    /**
     * Whether the touching join at a cut is split (J4): the join check's banked measure says it keeps more
     * than 6 s with no voice, and the run's output is audio only.
     */
    public function splitsAt(OutputEdgeEvidence $evidence, float $cut, bool $audioOnly): bool
    {
        return $audioOnly && JoinSplit::splits($evidence->recordedJoinAt($cut), audioOnly: true);
    }

    /**
     * @param  list<array{start_time: float, end_time: float}>  $spans
     */
    public function any(OutputEdgeEvidence $evidence, array $spans): bool
    {
        foreach ($spans as $index => $span) {
            $next = $spans[$index + 1]['start_time'] ?? null;
            if ($next !== null && abs((float) $next - (float) $span['end_time']) < 0.001 && $this->splitsAt($evidence, (float) $span['end_time'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The MP3's spans for a video run (J4b), or null where the MP3 is cut with the video: no join splits, or the
     * split list breaks {@see AudioSpanPair}'s rule, in which case the one encode makes both as before.
     *
     * @param  list<array{start_time: float, end_time: float}>  $video
     * @param  \Closure(): list<array{start_time: float, end_time: float}>  $split
     * @return list<array{start_time: float, end_time: float}>|null
     */
    public function audioSegments(OutputEdgeEvidence $evidence, array $video, \Closure $split): ?array
    {
        try {
            $audio = AudioSpanPair::guarded($video, $split());
        } catch (\InvalidArgumentException|OutputEdgeTimingsMissing) {
            return null;
        }

        return AudioSpanPair::differs($video, $audio) ? $audio : null;
    }

    /**
     * The spoken words an edge is placed among: the decoder's "*music*" is no word of speech (canary 163).
     *
     * @param  array{start: float, end: float, cues?: list<array{start: float, end: float, text: string}>, window_rule?: string, word_timing?: string}  $window
     * @return list<array{start: float, end: float, word: string}>
     */
    public function wordsBeside(OutputEdgeEvidence $evidence, array $window, bool $atSplitJoin): array
    {
        $payload = $evidence->decode($window);
        $words = $payload['spoken_words'];

        // J4: a phrase the decoder smeared over the dead air must not read as speech inside it (run 241).
        return $atSplitJoin ? DecodedWords::withoutSmear($words, $payload['tokens'] ?? $words) : $words;
    }

    /**
     * What is recorded of an edge at a join that is cut out.
     *
     * @param  'start'|'end'  $edge
     * @param  array<string, mixed>  $placed
     */
    public static function placed(int $index, string $edge, float $original, array $placed): EdgeDecision
    {
        return EdgeDecision::placed($index, $edge, $original, $placed['time'], EdgeReason::SplitJoinEdge, [...EdgeDecision::NO_WORDS,
            'chosen_pause' => $placed['chosen_pause'], 'word_before' => $placed['word_before'], 'word_after' => $placed['word_after'],
            'sentence_check' => null, 'moved_beside_song_from' => null, 'song_introduction' => null]);
    }
}
