<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\OutputPasses;

use App\Exceptions\OutputEdgeTimingsMissing;
use App\Models\ServiceSection;
use App\Services\ChurchService\AgreedEdgeWords;
use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SongEnds\LastNote;
use App\Services\ChurchService\OutputEdges\SongEnds\SongEnding;
use App\Services\ChurchService\OutputEdges\SongEnds\VoiceLeftAtEnd;
use App\Services\ChurchService\SongEndSpeechOnset;
use App\Services\ChurchService\SongMusicEdges;
use App\Services\ChurchService\SongStartGap;
use App\Services\Media\Audio\AudioTimeline;
use App\Services\Media\Audio\SustainedNotesTrack;

/** A song's start and end moved to its music. */
class SongsMusic
{
    public function __construct(
        private readonly AgreedEdgeWords $agreedEdgeWords,
        private readonly LastNote $lastNote,
        private readonly SongEndSpeechOnset $songEndSpeechOnset,
        private readonly SongMusicEdges $songMusicEdges,
        private readonly SongStartGap $songStartGap,
        private readonly VoiceLeftAtEnd $voiceLeftAtEnd,
    ) {}

    /**
     * A song's start and end where its music starts and ends, when the cut the other rules placed
     * clearly misses it ({@see SongMusicEdges}). An end moved onto talking over its last notes stops
     * before the first word overlapping decodes agree on (E33); without them it stays at the last note.
     * A start after talking opens in the gap between the last word and the first note
     * ({@see SongStartGap}; E9 as amended 24 December).
     *
     * An ending the separated voice and instruments placed (E29), an edge already refused for review
     * and an opening moved past the item before it are left alone. `song_music_edge` keeps the cut it
     * replaced, so the evidence prepared there stays the same ({@see SongEnding::cutBeforeTheMove()}).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @param  string|null  $lyrics  The song's own lyrics
     * @return list<array{start_time: float, end_time: float}>
     */
    public function apply(OutputEdgeEvidence $evidence, array $cues, array $sectionSpans, array $spans, array &$audit, ?AudioTimeline $timeline, ?string $lyrics = null): array
    {
        // Measured once for the whole recording, so asked for by every song.
        $evidence->sustainedNotes();
        if ($timeline === null) {
            return $spans;
        }
        $rule = $this->songMusicEdges;
        $track = null;
        $notes = static function () use ($evidence, &$track): ?SustainedNotesTrack {
            return $track ??= $evidence->sustainedNotes();
        };
        $songs = array_map(static fn (ServiceSection $song): array => ['start' => (float) $song->start_time, 'end' => (float) $song->end_time],
            array_values($evidence->songSections()->all()));

        foreach ($spans as $index => $span) {
            $own = (float) $sectionSpans[$index]['start_time'];
            $others = array_values(array_filter($songs, static fn (array $song): bool => abs($song['start'] - $own) > 0.001));

            foreach (['start', 'end'] as $edge) {
                $entries = array_filter($audit, static fn (array $entry): bool => $entry['span_index'] === $index && $entry['edge'] === $edge);
                if (array_any($entries, static fn (array $entry): bool => isset($entry['voice_removal']) || EdgeReason::of($entry) === EdgeReason::SongStartDependent && $entry['seconds_moved'] > 0.0
                    || in_array(EdgeReason::of($entry), [EdgeReason::AmbiguousCueAnchor, EdgeReason::SongEndUnresolved], true))) {
                    continue;
                }
                $placed = (float) $spans[$index][$edge.'_time'];
                if ($edge === 'start') {
                    $before = array_values(array_filter($others, static fn (array $song): bool => $song['start'] < $placed));
                    $music = $rule->start($timeline, $notes, $placed, $before, $cues);
                    $first = $music['time'] ?? $placed;
                    $opens = $this->songStartGap->start($evidence, $timeline, $first, ($music['reason'] ?? null) === EdgeReason::SongStartAfterTalking ? $placed : $first);
                    $music ??= $opens - $placed > EdgeTimings::CUE_BOUNDARY_TOLERANCE ? ['time' => $placed, 'reason' => EdgeReason::SongStartAfterLastWord] : null;
                } else {
                    $after = array_filter(array_column($others, 'start'), static fn (float $start): bool => $start >= $placed - EdgeTimings::SONG_END_REACH);
                    $music = $rule->end($timeline, $notes, $placed, $after === [] ? null : min($after));
                }
                if ($music === null) {
                    if ($edge === 'end') {
                        [$spans[$index], $audit] = $this->lastNote->keep($evidence, $index, $sectionSpans[$index], $spans[$index], $audit, $lyrics);
                    }

                    continue;
                }
                $time = $edge === 'start' ? $opens : $this->beforeTalkingOverTheLastNotes($evidence, $timeline, $music['time']);
                if (($edge === 'start' ? $time >= $spans[$index]['end_time'] : $time <= $spans[$index]['start_time'])
                    || ($music['reason'] === EdgeReason::SongEndMusicPlaysOn && $time <= $placed)) {
                    continue;
                }
                $spans[$index] = $edge === 'start'
                    ? ['start_time' => $time, 'end_time' => $spans[$index]['end_time']]
                    : ['start_time' => $spans[$index]['start_time'], 'end_time' => $time];
                $entry = array_first($entries);
                $audit = EdgeDecision::amend($audit, $index, $edge, (float) $sectionSpans[$index][$edge.'_time'], $time, $music['reason'],
                    ['song_music_edge' => ['placed_time' => $placed, 'placed_reason' => $entry['reason'] ?? null,
                        'placed_fade_out' => $entry['fade_out'] ?? null, 'music_time' => $music['time']],
                        ...($edge === 'end' ? ['fade_out' => SongMusicEdges::TAIL] : [])]);

                if ($edge === 'end' && $music['reason'] === EdgeReason::SongEndNoMusicLeft
                    && EdgeReason::of($entry) === EdgeReason::SongEndSilence) {
                    $key = EdgeDecision::indexIn($audit, $index, 'end');
                    if ($key !== null) {
                        $audit[$key] = $this->voiceLeftAtEnd->fromWhereItBegan($evidence, $spans[$index]['start_time'], $lyrics, $audit[$key], null);
                    }
                }
            }
        }

        return $spans;
    }

    /** The end the music gives, moved ahead of talking its banked decodes agree on; the same end when they are not banked. */
    private function beforeTalkingOverTheLastNotes(OutputEdgeEvidence $evidence, AudioTimeline $timeline, float $end): float
    {
        $agreement = $this->agreedEdgeWords;
        $windows = $this->songEndSpeechOnset->windows($end, $evidence->duration);
        $words = [];

        try {
            foreach ($windows as $name => $window) {
                $words[$name] = $agreement->aligned($evidence->decode($window)['tokens'], $window['start']);
            }
        } catch (OutputEdgeTimingsMissing) {
            return $end;
        }

        return $this->songMusicEdges->beforeTalking($timeline, $end, $words, $windows);
    }
}
