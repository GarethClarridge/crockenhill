<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\SoundLevels;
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
    /** What a song keeps after its last note, and the length its sound fades over. */
    public const float TAIL = 0.3;

    /** What a song keeps before its first note. */
    public const float LEAD = 0.2;

    /** A window with less speech than this is music alone. */
    public const float NO_SPEECH = 0.1;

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

    /** Talking before the music goes however short it is, down to where the cut is as good as on the music. */
    private const float KEPT_TALKING = 1.0;

    /**
     * What a move takes in must be music, and what it leaves out must not be. Over 997 songs, sound taken in
     * rightly was held notes for 52% of its length or more and wrongly for 16% or less (one bang before 3734);
     * sound left out rightly, 11% or less. Mains hum counts as neither: {@see SustainedNotesTrack}.
     */
    private const float LEAST_MUSIC_TAKEN_IN = 0.34;

    private const float MOST_MUSIC_LEFT_OUT = 0.22;

    /**
     * Talking before the music can open on the last notes of the song before it (2332, 0.38), but not be spoken over
     * music throughout (3516, 0.75). None of the other songs that open on talking read above 0.17.
     */
    private const float MOST_MUSIC_UNDER_TALKING = 0.45;

    /** Music that plays on for longer than this is not this song's outro. */
    private const float LONGEST_OUTRO = 30.0;

    /** A song this soon after another may open on the other's outro, so its start is left alone. */
    private const float BETWEEN_SONGS = 10.0;

    /** How many windows either way the music is looked for. */
    private const int REACH = 12;

    /**
     * How long is listened to after a first note, to tell music from a voice. Over 3 s, 280 of 281 real starts were
     * held notes for more than {@see LEAST_MUSIC_TAKEN_IN} of it, and 5 of 117 moments in someone's voice.
     */
    private const float MUSIC_CARRIES_ON = 3.0;

    /** A window of talking that reads as no music at all can hold this much of the music's start, at its very end. */
    private const float MUSIC_UNDER_LAST_WORDS = 1.0;

    /** Whisper's filler over sound it cannot hear is nobody talking. */
    private const array FILLER = ['thank you.', 'thank you', 'you', '.', 'amen.', 'amen', ''];

    /**
     * @param  \Closure(): ?SustainedNotesTrack  $notes  Read only when the windows say the cut misses the music
     * @param  float|null  $nextSong  Where the next song starts
     * @return array{time: float, reason: EdgeReason}|null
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
     * @return array{time: float, reason: EdgeReason}|null
     */
    public function start(AudioTimeline $timeline, \Closure $notes, float $cut, array $songsBefore, array $cues, ?SoundLevels $levels = null): ?array
    {
        $at = $timeline->windowAt($cut);
        $floor = $songsBefore === [] ? 0.0 : max(array_column($songsBefore, 'end'));

        if ($at === null) {
            return null;
        }

        $talk = $this->lastTalkingBeforeTheSong($timeline, $notes, $cut, $at, $floor);
        $after = $this->firstMusicAfter($timeline, $notes, $cut, $at, $talk, $cues);

        // Music with talking after it was the end of the song before, so there is no more of it to take in or keep.
        if ($after !== null && $talk > $at && $this->isMusicBeforeTalking($timeline, $at)) {
            return $after;
        }

        $intro = $this->takingInMusic($notes, $cut, $this->introductionBefore($timeline, $notes, $cut, $at, $floor));
        if ($intro !== null) {
            $intro['time'] = $this->beforeAttack($levels, $intro['time'] + self::LEAD, $floor, $cues);

            return $intro;
        }

        return $this->leavingOutNoMusic($notes, $cut, $after)
            ?? $this->nearFirstNote($timeline, $notes, $levels, $cut, $at, $floor, $cues);
    }

    /**
     * The attack precedes the first sustained pitch. Follow it back only to a quiet gap.
     *
     * @param  list<array{start:float,end:float,text:string}>  $cues
     */
    private function beforeAttack(?SoundLevels $levels, float $note, float $floor, array $cues): float
    {
        $placed = max($floor, $note - self::LEAD);
        $attack = $levels?->soundBegan(max($floor, $note - self::MUSIC_UNDER_LAST_WORDS), $note);
        if ($attack === null || $attack >= $note) {
            return $placed;
        }
        $start = max($floor, $attack - self::LEAD);

        return array_any($cues, static fn (array $cue): bool => $cue['end'] > $start && $cue['start'] < $placed) ? $placed : $start;
    }

    /**
     * Resolve smaller errors only around a clear instrumental start beside a quiet gap.
     *
     * @param  \Closure(): ?SustainedNotesTrack  $notes
     * @param  list<array{start:float,end:float,text:string}>  $cues
     * @return array{time:float,reason:EdgeReason}|null
     */
    private function nearFirstNote(AudioTimeline $timeline, \Closure $notes, ?SoundLevels $levels, float $cut, int $at, float $floor, array $cues): ?array
    {
        $window = $timeline->windows[$at];
        if ($levels === null || ! $this->holdsMusic($timeline, $at) || $window['speech'] >= self::NO_SPEECH
            || max($window['singing'], $window['choir'] ?? 1.0) >= self::NO_SINGING_YET) {
            return null;
        }
        $earliest = max($floor, $window['start'] - $timeline->windowSeconds);
        $note = $this->firstNote($notes, $window, $earliest);
        if ($note === null || $note <= $earliest || $note > $window['end'] || ($floor > 0 && $note - $floor < self::BETWEEN_SONGS)) {
            return null;
        }
        $start = $this->beforeAttack($levels, $note, $floor, $cues);
        if ($start < $cut) {
            // The preceding window must contain both the announcement and the first notes.
            if ($note >= $window['start'] || ! $this->holdsMusic($timeline, $at - 1)
                || $timeline->windows[$at - 1]['speech'] < self::TALKING || $cut - $start >= self::MISSED_INTRODUCTION
                || ! array_any($cues, static fn (array $cue): bool => $cue['end'] > $earliest && $cue['end'] <= $start)
                || array_any($cues, static fn (array $cue): bool => $cue['end'] > $start && $cue['start'] < $cut)
                || ! $levels->quietThroughout($start, $start + SoundLevels::HEARD_SECONDS)) {
                return null;
            }

            return $this->takingInMusic($notes, $cut, ['time' => $start, 'reason' => EdgeReason::SongStartMusicIntroduction]);
        }
        if ($start - $cut < EdgeTimings::DEAD_FEED_SECONDS || $this->musicBetween($notes, $cut, $start) > 0) {
            return null;
        }
        $samples = $levels->between($cut, $start);
        $last = $cut;
        foreach ($samples as $sample) {
            if (SoundLevels::MAXIMUM_SAMPLE_GAP + 0.0001 < $sample['time'] - $last || $sample['rms'] >= $levels->threshold) {
                return null;
            }
            $last = $sample['time'];
        }

        if ($start - $last > SoundLevels::MAXIMUM_SAMPLE_GAP + 0.0001 || $levels->deadSeconds($samples, $cut, $start) < EdgeTimings::DEAD_FEED_SECONDS) {
            return null;
        }

        return ['time' => $start, 'reason' => EdgeReason::SongStartBeforeAnyMusic];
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
     * @return array{time: float, reason: EdgeReason}|null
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

        return $time === null || $time - $cut < self::MISSED_ENDING ? null : ['time' => $time, 'reason' => EdgeReason::SongEndMusicPlaysOn];
    }

    /**
     * @param  \Closure(): ?SustainedNotesTrack  $notes
     * @return array{time: float, reason: EdgeReason}|null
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
            : ['time' => $stops + self::TAIL, 'reason' => EdgeReason::SongEndNoMusicLeft];
    }

    /**
     * The whole introduction, whoever talks over it (D6).
     *
     * @param  \Closure(): ?SustainedNotesTrack  $notes
     * @return array{time: float, reason: EdgeReason}|null
     */
    private function introductionBefore(AudioTimeline $timeline, \Closure $notes, float $cut, int $at, float $floor): ?array
    {
        $first = $this->holdsMusic($timeline, $at) ? $at : $at + 1;

        // A quiet introduction can fall below the classifier's music threshold. Trace
        // sustained notes back to confirmed music only across windows free of speech.
        if (! $this->holdsMusic($timeline, $first)) {
            $first = $at;
            while ($first > 0 && $at - $first < self::REACH && ! $this->holdsMusic($timeline, $first)) {
                $window = $timeline->windows[$first];
                if ($window['start'] < $floor || $window['speech'] >= self::NO_SPEECH
                    || $this->musicBetween($notes, $window['start'], $window['end']) < self::LEAST_MUSIC_TAKEN_IN) {
                    return null;
                }
                $first--;
            }
            if ($timeline->windows[$first]['start'] < $floor || $timeline->windows[$first]['speech'] >= self::NO_SPEECH) {
                return null;
            }
        }

        if ($floor > $cut || ! $this->holdsMusic($timeline, $first)) {
            return null;
        }

        while ($first > 0 && $at - $first <= self::REACH && $this->holdsMusic($timeline, $first - 1)
            && $timeline->windows[$first - 1]['start'] >= $floor) {
            $first--;
        }
        $window = $timeline->windows[$first];

        // The nearest the music could begin is one window earlier, so most starts need no notes read.
        if ($cut - ($window['start'] - $timeline->windowSeconds) < self::MISSED_INTRODUCTION) {
            return null;
        }
        $begins = null;
        for ($index = $first; $begins === null && $index <= max($at, $first); $index++) {
            $begins = $this->firstNote($notes, $timeline->windows[$index], max($floor, $window['start'] - $timeline->windowSeconds));
        }

        if ($begins === null || ($floor > 0.0 && $begins - $floor < self::BETWEEN_SONGS)) {
            return null;
        }
        $time = max(0.0, $begins - self::LEAD);

        return $cut - $time < self::MISSED_INTRODUCTION ? null : ['time' => $time, 'reason' => EdgeReason::SongStartMusicIntroduction];
    }

    /**
     * The last window of talking alone before the song's own music: talking and music do not overlap at a song's start
     * (operator, 24 December), so a note heard before it was in someone's voice (2895) or ended the song before (2888).
     *
     * @param  \Closure(): ?SustainedNotesTrack  $notes
     */
    private function lastTalkingBeforeTheSong(AudioTimeline $timeline, \Closure $notes, float $cut, int $at, float $floor): ?int
    {
        // Music at the cut is this song's own, unless another song has only just finished.
        if ($this->isMusicBeforeTalking($timeline, $at) && ($floor === 0.0 || $cut - $floor > self::BETWEEN_SONGS)) {
            return null;
        }
        $last = null;
        $settled = 0;

        for ($index = $at; isset($timeline->windows[$index]) && $index - $at <= self::REACH && $settled < 2; $index++) {
            $window = $timeline->windows[$index];

            if ($window['speech'] >= self::TALKING) {
                $last = $window['music'] < self::NO_MUSIC || $this->musicBetween($notes, $window['start'], $window['end']) < self::LEAST_MUSIC_TAKEN_IN ? $index : $last;
            } elseif ($index > $at && max($window['singing'], $window['choir'] ?? 1.0) >= self::NO_SINGING_YET) {
                // Talking alone on both sides: it was still the talking (336017, a verse read aloud), not the song.
                if ($this->isTalkingAlone($timeline, $index - 1) && $this->isTalkingAlone($timeline, $index + 1)) {
                    continue;
                }
                break;
            } elseif ($index > $at && $this->holdsMusic($timeline, $index)) {
                $settled++;
            }
        }

        return $last;
    }

    /**
     * The song starts at its music, without the talking before it (E9 as amended 24 December).
     *
     * @param  \Closure(): ?SustainedNotesTrack  $notes
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array{time: float, reason: EdgeReason}|null
     */
    private function firstMusicAfter(AudioTimeline $timeline, \Closure $notes, float $cut, int $at, ?int $talk, array $cues): ?array
    {
        // Music at the cut with no talking after it is the song's opening, however softly it begins.
        if ($talk === null && $this->isMusicBeforeTalking($timeline, $at)) {
            return null;
        }
        $begins = null;
        $earliest = $talk === null ? $cut : max($cut, $timeline->windows[$talk]['music'] < self::NO_MUSIC
            ? $timeline->windows[$talk]['end'] - self::MUSIC_UNDER_LAST_WORDS : $timeline->windows[$talk]['start']);

        for ($index = $talk ?? $at; $begins === null && isset($timeline->windows[$index]) && $index - $at <= self::REACH + 1; $index++) {
            $window = $timeline->windows[$index];

            if ($this->holdsMusic($timeline, $index)) {
                $begins = $this->firstNote($notes, $window, $earliest);
            }

            // Singing with no note held in it (4230): the song has begun, and its notes cannot say where.
            if ($window['speech'] < self::TALKING && max($window['singing'], $window['choir'] ?? 1.0) >= self::NO_SINGING_YET
                && ($begins === null || $begins > $window['end'])) {
                return null;
            }
        }

        if ($begins === null) {
            return null;
        }
        $said = array_any($cues, static fn (array $cue): bool => $cue['start'] < $begins && $cue['end'] > $cut + self::TAIL
            && ! in_array(mb_strtolower(trim($cue['text'])), self::FILLER, true));

        return $begins - self::LEAD - $cut < ($said ? self::KEPT_TALKING : self::KEPT_WAIT) ? null
            : ['time' => $begins - self::LEAD, 'reason' => $said ? EdgeReason::SongStartAfterTalking : EdgeReason::SongStartBeforeAnyMusic];
    }

    /**
     * Where a window's music began, unless what was heard there is a moment's note in a voice (1374).
     * A window can read as music before its first note, so that is looked for just past it too.
     *
     * @param  \Closure(): ?SustainedNotesTrack  $notes
     * @param  array{end: float}  $window
     */
    private function firstNote(\Closure $notes, array $window, float $earliest): ?float
    {
        foreach ([$window['end'] - 0.5, $window['end'] + 2.0] as $from) {
            $begins = $notes()?->musicStartsBefore($from, $earliest);

            if ($begins !== null && $this->musicBetween($notes, $begins, $begins + self::MUSIC_CARRIES_ON) >= self::LEAST_MUSIC_TAKEN_IN) {
                return $begins;
            }
        }

        return null;
    }

    /**
     * @param  \Closure(): ?SustainedNotesTrack  $notes
     * @param  array{time: float, reason: EdgeReason}|null  $move
     * @return array{time: float, reason: EdgeReason}|null
     */
    private function takingInMusic(\Closure $notes, float $cut, ?array $move): ?array
    {
        return $move !== null && $this->musicBetween($notes, $cut, $move['time']) >= self::LEAST_MUSIC_TAKEN_IN ? $move : null;
    }

    /**
     * @param  \Closure(): ?SustainedNotesTrack  $notes
     * @param  array{time: float, reason: EdgeReason}|null  $move
     * @return array{time: float, reason: EdgeReason}|null
     */
    private function leavingOutNoMusic(\Closure $notes, float $cut, ?array $move): ?array
    {
        $most = ($move['reason'] ?? null) === EdgeReason::SongStartAfterTalking ? self::MOST_MUSIC_UNDER_TALKING : self::MOST_MUSIC_LEFT_OUT;

        return $move !== null && $this->musicBetween($notes, $cut, $move['time']) <= $most ? $move : null;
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

    /** Whether a window holds music and nobody is plainly talking in it. */
    private function isMusicBeforeTalking(AudioTimeline $timeline, int $window): bool
    {
        return $this->holdsMusic($timeline, $window) && $timeline->windows[$window]['speech'] < self::TALKING;
    }

    /** Whether someone is plainly talking in a window that holds no music and no singing. */
    private function isTalkingAlone(AudioTimeline $timeline, int $window): bool
    {
        $scores = $timeline->windows[$window] ?? null;

        return $scores !== null && $scores['speech'] >= self::TALKING && $scores['music'] < self::NO_MUSIC
            && max($scores['singing'], $scores['choir'] ?? 1.0) < self::NO_SINGING_YET;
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
