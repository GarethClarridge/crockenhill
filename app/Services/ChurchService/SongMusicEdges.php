<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Services\ChurchService\Structure\MovedIntroductionTranscript;
use App\Services\ChurchService\Structure\SongMusicalIntroduction;
use App\Services\Media\Audio\AudioTimeline;
use App\Services\Media\Audio\SustainedNotesTrack;

/**
 * Puts a song's start and end where its music starts and ends, when the placed cut clearly misses them.
 *
 * The planner places a song's end by silence or by words, and its start by words. A noisy room never
 * falls silent, so some songs ran on over nothing; the decoder stretches the first spoken words back
 * over an outro, so others stopped while the band played on; and a start placed by its words left out
 * a short introduction. The classifier heard all of them: every one of the 26 edges the operator set by ear
 * on 23 December has the music switch on or off in, or beside, its 5 s window.
 *
 * So the classifier's windows say whether the cut misses the music, and only then does
 * {@see SustainedNotesTrack} say when, to a tenth of a second. A cut near enough is left alone: the
 * limits below keep the edges ruled right by ear. Measured over 997 finished songs, it moves 25 of
 * the 26 and 36 other edges, all since heard as right or within an earlier ruling, and puts ten starts
 * the operator had set by ear in earlier rounds, none used to build it, within 3 s of where they set them.
 */
final class SongMusicEdges
{
    public const string END_PLAYS_ON = 'song_end_music_plays_on';

    public const string END_NO_MUSIC_LEFT = 'song_end_no_music_left';

    public const string START_INTRODUCTION = 'song_start_music_introduction';

    public const string START_BEFORE_ANY_MUSIC = 'song_start_before_any_music';

    /** What a song keeps after its last note, and the length its sound fades over. */
    public const float TAIL = 0.3;

    /** What a song keeps before its first note. */
    private const float LEAD = 0.2;

    /** A window with less speech than this is music alone. */
    private const float NO_SPEECH = 0.1;

    /** Someone is heard talking in a window from this score: "Please sit down" over a last chord read 0.43–0.47. */
    private const float TALKING = 0.4;

    /** Below all three of these a window holds no music: quiet singing at a song's end read 0.12 music and 0.013 singing or more. */
    private const float NO_MUSIC = 0.1;

    private const float NO_SINGING = 0.01;

    /** Before a song, a window with less than this of either kind of singing has none of the song in it. */
    private const float NO_SINGING_YET = 0.02;

    /** The least music a cut must have missed, or silence it must have kept, before it moves. */
    private const float MISSED_ENDING = 2.5;

    private const float KEPT_SILENCE = 6.5;

    private const float MISSED_INTRODUCTION = 3.5;

    private const float KEPT_WAIT = 5.0;

    /**
     * What a move takes in must be music, and what it leaves out must not be. Over 997 songs, sound taken in
     * rightly was held notes for 52% of its length or more and wrongly for 16% or less (one bang before 3734);
     * sound left out rightly, 11% or less. Mains hum counts as neither: {@see SustainedNotesTrack}.
     */
    private const float LEAST_MUSIC_TAKEN_IN = 0.34;

    private const float MOST_MUSIC_LEFT_OUT = 0.22;

    /** Music that plays on for longer than this is not this song's outro. */
    private const float LONGEST_OUTRO = 30.0;

    /** A song this soon after another may open on the other's outro, so its start is left alone. */
    private const float BETWEEN_SONGS = 10.0;

    /** How many windows either way the music is looked for. */
    private const int REACH = 12;

    /** Whisper's filler over sound it cannot hear is not a spoken introduction. */
    private const array FILLER = ['thank you.', 'thank you', 'you', '.', 'amen.', 'amen', ''];

    /**
     * @param  \Closure(): ?SustainedNotesTrack  $notes  Read only when the windows say the cut misses the music
     * @param  float|null  $nextSong  Where the next song starts
     * @return array{time: float, reason: string}|null
     */
    public function end(AudioTimeline $timeline, \Closure $notes, float $cut, ?float $nextSong): ?array
    {
        $at = $timeline->windowAt(max(0.0, $cut - 0.05));

        if ($at === null) {
            return null;
        }

        return $this->isMusicAlone($timeline, $at)
            ? $this->takingInMusic($notes, $cut, $this->endOfTheOutro($timeline, $notes, $cut, $at, $nextSong))
            : $this->leavingOutNoMusic($notes, $cut, $this->endOfTheMusicBefore($timeline, $notes, $cut, $at));
    }

    /**
     * @param  \Closure(): ?SustainedNotesTrack  $notes
     * @param  list<array{start: float, end: float}>  $songsBefore  Songs that start before this one
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array{time: float, reason: string}|null
     */
    public function start(AudioTimeline $timeline, \Closure $notes, float $cut, array $songsBefore, array $cues): ?array
    {
        $at = $timeline->windowAt($cut);
        $floor = $songsBefore === [] ? 0.0 : max(array_column($songsBefore, 'end'));

        if ($at === null) {
            return null;
        }

        return $this->takingInMusic($notes, $cut, $this->introductionBefore($timeline, $notes, $cut, $at, $floor, $cues))
            ?? $this->leavingOutNoMusic($notes, $cut, $this->firstMusicAfter($timeline, $notes, $cut, $at, $cues));
    }

    /**
     * The end moved ahead of talking over the last notes (E33: no spoken words in a song), from
     * overlapping decodes taken at that end. Sung lines are left alone: only a run of agreed words
     * where the classifier hears speech counts.
     *
     * @param  array<string, list<array{start: float, end: float, word: string}>>  $words  Each window's aligned words
     * @param  array<string, array{start: float, end: float}>  $windows
     */
    public function beforeTalking(AudioTimeline $timeline, float $end, array $words, array $windows): float
    {
        $agreement = app(AgreedEdgeWords::class);
        $talking = array_values(array_filter($agreement->agreed($words, $windows), fn (array $word): bool => $this->isTalkingAt($timeline, $word['start'])));
        $run = array_find($agreement->runs($talking, 1.5), static fn (array $run): bool => count($run) >= 2);

        return $run === null ? $end : min($end, $run[0]['start'] - SongEndSpeechOnset::LEAD);
    }

    /**
     * @param  \Closure(): ?SustainedNotesTrack  $notes
     * @return array{time: float, reason: string}|null
     */
    private function endOfTheOutro(AudioTimeline $timeline, \Closure $notes, float $cut, int $at, ?float $nextSong): ?array
    {
        $last = $at;

        while ($this->isMusicAlone($timeline, $last + 1) && $timeline->windows[$last + 1]['end'] <= $cut + self::LONGEST_OUTRO + $timeline->windowSeconds) {
            $last++;
        }
        $until = $timeline->windows[$last]['end'];

        if ($until - $cut < self::MISSED_ENDING || $until - $cut > self::LONGEST_OUTRO || ($nextSong !== null && $until > $nextSong - 1.5)) {
            return null;
        }

        // The music can end in the next window, under someone talking, but not in one that holds only talking.
        $limit = min($until + $timeline->windowSeconds + 2.0, $nextSong ?? INF);
        for ($window = $last + 1; isset($timeline->windows[$window]) && $timeline->windows[$window]['start'] < $limit; $window++) {
            if ($timeline->windows[$window]['speech'] >= AudioTimeline::SPEECH_CUTOFF && $timeline->windows[$window]['music'] < self::NO_MUSIC) {
                $limit = $timeline->windows[$window]['start'];
            }
        }
        $stops = $notes()?->musicStopsAfter($until - 4.5, $limit);
        $time = $stops === null ? null : min($stops + self::TAIL, $limit);

        return $time === null || $time - $cut < self::MISSED_ENDING ? null : ['time' => $time, 'reason' => self::END_PLAYS_ON];
    }

    /**
     * @param  \Closure(): ?SustainedNotesTrack  $notes
     * @return array{time: float, reason: string}|null
     */
    private function endOfTheMusicBefore(AudioTimeline $timeline, \Closure $notes, float $cut, int $at): ?array
    {
        $last = $at;

        while ($last > 0 && $at - $last <= self::REACH && $this->holdsNoMusic($timeline, $last)) {
            $last--;
        }

        if ($last === $at || $this->holdsNoMusic($timeline, $last)) {
            return null;
        }
        $window = $timeline->windows[$last];
        $limit = min($window['end'] + $timeline->windowSeconds + 2.0, $cut);
        $track = $notes();
        $stops = $track?->musicStopsAfter($window['start'] + 0.5, $limit) ?? $track?->musicStopsAfter($window['start'] - 4.5, $limit);

        return $stops === null || $cut - $stops - self::TAIL < self::KEPT_SILENCE ? null
            : ['time' => $stops + self::TAIL, 'reason' => self::END_NO_MUSIC_LEFT];
    }

    /**
     * A start inside a spoken line moves to its end, as {@see SongMusicalIntroduction}'s does: a song
     * never opens mid-sentence (1374, whose leader talks over the introduction, keeps its start).
     *
     * @param  \Closure(): ?SustainedNotesTrack  $notes
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array{time: float, reason: string}|null
     */
    private function introductionBefore(AudioTimeline $timeline, \Closure $notes, float $cut, int $at, float $floor, array $cues): ?array
    {
        $first = $this->holdsMusic($timeline, $at) ? $at : $at + 1;

        if ($floor > $cut || ! $this->holdsMusic($timeline, $first)) {
            return null;
        }

        while ($first > 0 && $at - $first <= self::REACH && $this->holdsMusic($timeline, $first - 1)
            && $timeline->windows[$first - 1]['speech'] < AudioTimeline::SPEECH_CUTOFF && $timeline->windows[$first - 1]['start'] >= $floor) {
            $first--;
        }
        $window = $timeline->windows[$first];

        // The nearest the music could begin is one window earlier, so most starts need no notes read.
        if ($cut - ($window['start'] - $timeline->windowSeconds) < self::MISSED_INTRODUCTION) {
            return null;
        }
        $begins = $notes()?->musicStartsBefore($window['end'] - 0.5, max($floor, $window['start'] - $timeline->windowSeconds));

        if ($begins === null || ($floor > 0.0 && $begins - $floor < self::BETWEEN_SONGS)) {
            return null;
        }
        $time = app(MovedIntroductionTranscript::class)->outsideSpeech(max(0.0, $begins - self::LEAD), $cues);

        return $cut - $time < self::MISSED_INTRODUCTION ? null : ['time' => $time, 'reason' => self::START_INTRODUCTION];
    }

    /**
     * @param  \Closure(): ?SustainedNotesTrack  $notes
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array{time: float, reason: string}|null
     */
    private function firstMusicAfter(AudioTimeline $timeline, \Closure $notes, float $cut, int $at, array $cues): ?array
    {
        $first = $at;

        while (isset($timeline->windows[$first]) && $first - $at <= self::REACH && ! $this->holdsMusic($timeline, $first)
            && max($timeline->windows[$first]['singing'], $timeline->windows[$first]['choir'] ?? 1.0) < self::NO_SINGING_YET) {
            $first++;
        }

        if ($first === $at || ! $this->holdsMusic($timeline, $first)) {
            return null;
        }
        $window = $timeline->windows[$first];
        $begins = $notes()?->musicStartsBefore($window['end'] - 0.5, max($cut, $window['start'] - $timeline->windowSeconds));

        if ($begins === null || $begins - self::LEAD - $cut < self::KEPT_WAIT) {
            return null;
        }

        // A spoken introduction may stay (E9): only a wait with nothing said in it goes.
        $said = array_any($cues, static fn (array $cue): bool => $cue['start'] < $begins && $cue['end'] > $cut + self::TAIL
            && ! in_array(mb_strtolower(trim($cue['text'])), self::FILLER, true));

        return $said ? null : ['time' => $begins - self::LEAD, 'reason' => self::START_BEFORE_ANY_MUSIC];
    }

    /**
     * @param  \Closure(): ?SustainedNotesTrack  $notes
     * @param  array{time: float, reason: string}|null  $move
     * @return array{time: float, reason: string}|null
     */
    private function takingInMusic(\Closure $notes, float $cut, ?array $move): ?array
    {
        return $move !== null && $this->musicBetween($notes, $cut, $move['time']) >= self::LEAST_MUSIC_TAKEN_IN ? $move : null;
    }

    /**
     * @param  \Closure(): ?SustainedNotesTrack  $notes
     * @param  array{time: float, reason: string}|null  $move
     * @return array{time: float, reason: string}|null
     */
    private function leavingOutNoMusic(\Closure $notes, float $cut, ?array $move): ?array
    {
        return $move !== null && $this->musicBetween($notes, $cut, $move['time']) <= self::MOST_MUSIC_LEFT_OUT ? $move : null;
    }

    /** @param  \Closure(): ?SustainedNotesTrack  $notes */
    private function musicBetween(\Closure $notes, float $cut, float $time): float
    {
        return $notes()?->shareHeard(min($cut, $time), max($cut, $time)) ?? 0.0;
    }

    private function holdsMusic(AudioTimeline $timeline, int $window): bool
    {
        return ($timeline->windows[$window]['music'] ?? 0.0) >= AudioTimeline::MUSIC_CUTOFF;
    }

    private function isMusicAlone(AudioTimeline $timeline, int $window): bool
    {
        return $this->holdsMusic($timeline, $window) && $timeline->windows[$window]['speech'] < self::NO_SPEECH;
    }

    private function holdsNoMusic(AudioTimeline $timeline, int $window): bool
    {
        $scores = $timeline->windows[$window];

        return $scores['music'] < self::NO_MUSIC && $scores['singing'] < self::NO_SINGING && ($scores['choir'] ?? 1.0) < self::NO_SINGING;
    }

    /** Whether the classifier hears talking at a time, or in a window opening within a second of it. */
    private function isTalkingAt(AudioTimeline $timeline, float $time): bool
    {
        return array_any([$time, $time + 1.0], static function (float $time) use ($timeline): bool {
            $window = $timeline->windowAt($time);

            return $window !== null && $timeline->windows[$window]['speech'] >= self::TALKING;
        });
    }
}
