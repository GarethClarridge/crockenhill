<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SongEnds;

use App\Enums\SoundClass;
use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\ChurchService\OutputEdges\WordEdges\HeardOpening;
use App\Services\ChurchService\TranscriptCueEvidence;
use App\Services\Media\Audio\AudioTimeline;

/** A song's end from its transcript lines, levels and classifier: the silence it ends at, or the speech after it. */
class SilenceOrSpeech
{
    /**
     * A cue whose words come again this close by is a repeated line, not the onset of a
     * spoken phrase a held word may not run into (1023): the whole of a song end's reach.
     */
    private const HELD_WORD_REPEATED_CUE = EdgeTimings::SONG_END_REACH;

    /** Seconds of a song's own singing before its end that the pause ending it may reach back into. */
    private const SONG_END_PAUSE_REACH = 1.0;

    public function __construct(
        private readonly HeardOpening $heardOpening,
        private readonly SongFade $songFade,
        private readonly SpeechAfterSong $speechAfterSong,
        private readonly SungWords $sungWords,
    ) {}

    /**
     * A song ends when someone starts talking or at silence, whichever comes first (operator,
     * 2026-10-06), not at its last word: a sung last word is held, and the outro has no words at
     * all. Silence is the run's level below its threshold for a second after the song's last
     * sound; the speech is the first word the evidence says was spoken, and the cut goes in the
     * gap just before it.
     *
     * Canary 12's ten song ends that ran on (B1–B3): the speech can start inside the section
     * (benedictions, "Thank you, Aled", a prayer line), under a cue stretched over the singing,
     * and decoded words can be smeared over seconds of outro. So the classifier's timeline says
     * where the singing stops for good ({@see SungWords::singingStops()}), smeared words are not sound,
     * and the onset is a heard word: the opening words of the speech's cue, or the first plausible
     * word the classifier hears as speech. An onset is established when the gap before it is
     * observed. Otherwise the edge is unresolved ({@see EdgeReason::SongEndUnresolved}), never moved
     * to a larger pause inside the speech: the largest pause near the old edge sat after "…to you"
     * ten seconds into 1311 §4875's speech, and before 1250 §3131's last sung line. Speech with no
     * words decoded at all keeps the whole-cue rule.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}|null  $window  The window around the song's end
     * @return array<string, mixed>|null
     */
    public function place(OutputEdgeEvidence $evidence, array $cues, ?array $window, float $end, ?SoundLevels $levels, ?AudioTimeline $timeline, bool $requireSustainedReturn): ?array
    {
        $singing = $this->sungWords->singingStops($timeline, $end);
        $from = $singing !== null && $singing['inside'] ? min($singing['from'], $end) : $end;
        $heard = $window !== null ? DecodedWords::withWindow($evidence->decode($window)['words'], $window) : [];
        $speech = $this->speechAfterSong->speechAfterSong($cues, $end, $levels, $timeline, $singing, $this->speechAfterSong->songAfter($this->speechAfterSong->songStarts($evidence), $end) !== null);
        $speechWords = [];

        if ($speech !== null) {
            $speechWindow = $evidence->timingWindow($cues, $speech['start']);
            $speechWords = $speechWindow !== null ? DecodedWords::withWindow($evidence->decode($speechWindow)['words'], $speechWindow) : [];
        }

        $words = DecodedWords::merged([...$heard, ...$speechWords]);
        $floor = $from < $end ? $from : min($end, $speech['start'] ?? $end) - self::SONG_END_PAUSE_REACH;
        $onsets = array_values(array_filter([
            // The cue's own decode says where its opening is: an overlapping window can hear the
            // same words half a second apart (964 §878), which is not a second occurrence.
            $speech !== null && $speechWords !== [] ? $this->heardOpening->openingHeard($speech, DecodedWords::merged($speechWords), $floor) : null,
            $singing !== null ? $this->firstSpokenWord($words, $timeline, $from) : null,
        ]));
        // A word smeared beyond the anchor's reach does not start where it was said (1311 §4931's
        // "Well," over 2.4 s of singing); a drawn-out first word can (1304 §4884's "and", 1.6 s).
        $onsets = array_values(array_filter($onsets, static fn (array $onset): bool => $onset['word']['end'] - $onset['word']['start'] <= EdgeTimings::ANCHOR_REACH));
        $bounds = [$end + EdgeTimings::SONG_END_REACH, ...array_map(static fn (array $onset): float => $onset['word']['start'], $onsets)];

        // A cue opening where the classifier hears no speech is not where speech starts: 1117
        // §1959's announcement cue opens in music alone at 713.62, twelve seconds before it is
        // heard, and the cut there faded out the last sung word (canary 13).
        $speechHeardBy = $speech !== null && TranscriptCueEvidence::isEvidence($speech, $timeline) ? $this->speechHeardBy($timeline, $speech['start']) : null;
        if ($speechHeardBy !== null) {
            $bounds[] = $speech['start'];
        }

        if ($singing !== null) {
            $bounds[] = $singing['speech_by'];
        }

        // A song followed by another song with no speech between them ends by the next one's
        // start: with the next song's singing no longer taken for speech, 1250 §3127 ran on into
        // "O come, O come, Emmanuel" (canary 13).
        $nextSong = $this->speechAfterSong->songAfter($this->speechAfterSong->songStarts($evidence), $end);

        if ($nextSong !== null) {
            $bounds[] = max($end, $nextSong);
        }

        $until = min($bounds);
        $lastSound = $from;

        foreach ($words as $word) {
            if ($word['end'] <= $until && $this->sungWords->isSung($word, $timeline)) {
                $lastSound = max($lastSound, $word['end']);
            }
        }

        // The first silence ends the song unless music sustains a return. A cue start the
        // classifier hears speech after, not at, has not shown speech there: a second of silence
        // before that speech window ends is still the song's end. 954 §901's "Our gracious…" opened
        // in the music 6.5 s before it was said, after 3.9 s of silence (heard 10-20); 1216 §2655's
        // "Well, let's pray" opened 6 s before, and its cut there took the outro (heard 10-26). The
        // second of silence must pass before the cue has finished: 1366 §4567's "Prayer and commit
        // our service to the Lord. Let's pray." is spliced straight onto the recorded song, and its
        // only silence began as "pray" ended (heard 10-28).
        $silenceUntil = $speechHeardBy !== null && abs($until - $speech['start']) < 0.001
            ? max($until, min($speechHeardBy, $speech['end'] - SoundLevels::SONG_END_SILENCE_SECONDS)) : $until;
        $silence = $levels !== null ? $this->beforeMusicResumes(
            fn (float $from): ?float => $levels->silenceOnset($from, $silenceUntil),
            $levels, $timeline, $lastSound, $silenceUntil, $requireSustainedReturn,
        ) : null;

        if ($silence !== null) {
            return ['time' => $silence, 'chosen_pause' => null, 'word_before' => null, 'word_after' => null,
                'reason' => EdgeReason::SongEndSilence->value, 'speech_cue' => $speech];
        }

        foreach ($onsets as $onset) {
            if ($onset['established'] && abs($onset['word']['start'] - $until) < 0.001) {
                $pause = $onset['pause'];

                $time = $this->cutInGap($pause, $lastSound, $until);

                return ['time' => $time, 'chosen_pause' => $pause,
                    'word_before' => $onset['word_before'], 'word_after' => DecodedWords::plain($onset['word']),
                    'reason' => EdgeReason::SongEndSpeech->value, 'speech_cue' => $speech, 'fade_out' => $this->songFade->length($time, $lastSound), 'last_sound' => $lastSound];
            }
        }

        $classifierOnset = $singing !== null && $until < ($speech['start'] ?? INF) - 0.001;

        if (($speech === null || $speechWords === []) && ! $classifierOnset) {
            return null;
        }

        // Where only the sound says speech has begun, the song ends at the first quiet after its
        // singing; where a cue's words do, in the gap just before them, since a quiet earlier on
        // can be a breath between sung lines.
        $textBound = $speech !== null && (abs($until - $speech['start']) < 0.001 || array_any($onsets,
            static fn (array $onset): bool => abs($onset['word']['start'] - $until) < 0.001 && ($onset['source'] ?? null) === 'opening'));
        // Where only the classifier bounds the speech, and its first window of speech holds speech
        // alone after the section, the speaking was under way at that window's start: 1221 §2730's
        // benediction was kept to 4205, the end of a window of speech alone from 4200 (canary 13).
        // Silence and a heard onset above still use the window's end: speech alone can open on a
        // pause. A window starting inside the section is the song's own run-on (1311 §4971).
        if (! $textBound && $singing !== null && ! $singing['inside'] && $singing['speech_alone_from'] !== null && abs($until - $singing['speech_by']) < 0.001) {
            $until = max($lastSound, $singing['speech_alone_from']);
        }
        $quiet = $levels !== null && ! $textBound ? $this->beforeMusicResumes(fn (float $from): ?array => $levels->firstQuiet($from, $until), $levels, $timeline, $lastSound, $until) : null;
        $gap = $quiet ?? $this->lastGap($words, min($lastSound, $floor), $until);
        // A long decoded word can stand over the final sung phrase (1212's “Lord”). Its preceding
        // word gap cannot end the song when sound resumes in classified music after that gap.
        if ($nextSong === null && $quiet === null && $gap !== null && $levels !== null && $timeline !== null
            && array_any($words, static fn (array $word): bool => $word['end'] - $word['start'] > EdgeTimings::ANCHOR_REACH
                && $word['start'] >= $gap['end'] - 0.001 && $word['start'] < $until
                && $timeline->musicShare($word['start'], min($word['end'], $until)) > 0.0)) {
            $afterMusic = $this->beforeMusicResumes(fn (float $from): ?array => $this->lastGap($words, $from, $until), $levels, $timeline, min($lastSound, $floor), $until);
            $extendedCut = $this->cutInGap($afterMusic, $lastSound, $until);
            // Do not carry a song into a distinct spoken phrase (1211, 1250). Ending just
            // before it is still safe. Repeated cues are unreliable (1023), and short
            // smeared cues such as 1212's “Oh Lord” do not establish a phrase's onset.
            $insidePhrase = array_any($cues, static fn (array $cue): bool => $cue['start'] < $extendedCut && $cue['end'] > $extendedCut
                && count(TranscriptCueEvidence::tokens($cue['text'])) >= 3
                && array_any($words, static fn (array $word): bool => $word['end'] - $word['start'] > EdgeTimings::ANCHOR_REACH
                    && $word['start'] >= $gap['end'] - 0.001 && $word['start'] < $until
                    && array_intersect(TranscriptCueEvidence::tokens($word['word']), TranscriptCueEvidence::tokens($cue['text'])) !== [])
                && ! array_any($cues, static fn (array $other): bool => $other['start'] !== $cue['start']
                    && abs($other['start'] - $cue['start']) <= self::HELD_WORD_REPEATED_CUE
                    && TranscriptCueEvidence::tokens($other['text']) === TranscriptCueEvidence::tokens($cue['text'])));
            if (! $insidePhrase && ($afterMusic === null || abs($afterMusic['end'] - $gap['end']) > EdgeTimings::CUE_BOUNDARY_TOLERANCE)) {
                $gap = $afterMusic;
            }
        }

        $time = $gap !== null && $quiet !== null ? $gap['start'] + min(SoundLevels::SONG_END_SILENCE_TAIL, ($gap['end'] - $gap['start']) / 2)
            : $this->cutInGap($gap, $lastSound, $until);
        // Only the reach bounds the search: nothing says where the speech starts.
        $unidentified = abs($until - ($end + EdgeTimings::SONG_END_REACH)) < 0.001;

        return ['time' => $time, 'chosen_pause' => $gap, 'word_before' => null, 'word_after' => null,
            'reason' => ($unidentified ? EdgeReason::SongEndUnresolved : EdgeReason::SongEndFade)->value, 'speech_cue' => $speech, 'onset_bound' => $until,
            ...($unidentified ? [] : ['fade_out' => $this->songFade->length($time, $lastSound), 'last_sound' => $lastSound])];
    }

    /**
     * The cut in a word gap: just before the next word, or at most half the gap back from it;
     * with no gap, just before the bound, and never before the last sung sound.
     *
     * @param  array{start: float, end: float}|null  $gap
     */
    private function cutInGap(?array $gap, float $lastSound, float $until): float
    {
        return $gap !== null ? $gap['end'] - min(0.1, ($gap['end'] - $gap['start']) / 2) : max(min($lastSound, $until), $until - 0.1);
    }

    /**
     * The first plausible word after the singing stops that the classifier hears as speech
     * ({@see self::heardAsSpeech()}), followed by another plausible word: a sung line it
     * half-hears as speech before the outro is the song's, and a lone word between smeared ones
     * is not speech the decode placed (1311 §4931's "a").
     *
     * @param  list<array{start: float, end: float, word: string, window_start: float}>  $words  In time order
     * @return array{word: array{start: float, end: float, word: string, window_start: float}, established: bool, pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, source?: string}|null
     */
    private function firstSpokenWord(array $words, ?AudioTimeline $timeline, float $from): ?array
    {
        if ($timeline === null) {
            return null;
        }

        foreach ($words as $index => $word) {
            $window = $timeline->windowAt(($word['start'] + $word['end']) / 2);

            $next = $words[$index + 1] ?? null;

            if ($word['start'] < $from || $word['end'] - $word['start'] > EdgeTimings::LONGEST_HEARD_WORD || $window === null
                || $timeline->windows[$window]['speech'] < AudioTimeline::SPEECH_CUTOFF
                || ! $this->heardAsSpeech($timeline, $window)
                || $word['end'] - $word['start'] > EdgeTimings::LONGEST_SPOKEN_WORD
                || $next === null || $next['end'] - $next['start'] > EdgeTimings::LONGEST_SPOKEN_WORD) {
                continue;
            }

            return $this->heardOpening->onset($words, $index);
        }

        return null;
    }

    /**
     * A window the classifier hears as speech alone, or holding music too only where speech alone
     * follows it: quick singing at speaking pace is music and speech at once, and is followed by
     * the outro or silence, not by speech (Codex review; 1028 §1400, 964 §4965 and 1304 §3870 all
     * open in such a window followed by speech alone).
     */
    private function heardAsSpeech(AudioTimeline $timeline, int $window): bool
    {
        return match ($timeline->classOf($window)) {
            SoundClass::Speech => true,
            SoundClass::Mixed => $window < $timeline->windowCount() - 1 && $timeline->classOf($window + 1) === SoundClass::Speech,
            default => false,
        };
    }

    /**
     * The first silence or quiet a finder returns from a time on that the music does not come back
     * after before the bound: sound returning in a window the classifier hears as music alone
     * means the song played on, so the search starts again there. After a measured silence,
     * the returning sound must stay above the threshold for as long as the silence had to last.
     *
     * @template T of float|array{start: float, end: float}
     *
     * @param  \Closure(float): (T|null)  $find
     * @return T|null
     */
    private function beforeMusicResumes(\Closure $find, SoundLevels $levels, ?AudioTimeline $timeline, float $from, float $until, bool $requireSustainedReturn = false): float|array|null
    {
        while (($found = $find($from)) !== null) {
            $at = is_array($found) ? $found['start'] : $found;
            $back = null;
            $confirmed = false;

            foreach ($levels->samples as $sample) {
                if ($sample['time'] <= $at) {
                    continue;
                }

                if ($sample['time'] >= $until || ($back !== null && $sample['rms'] < $levels->threshold)) {
                    break;
                }

                if ($sample['rms'] < $levels->threshold) {
                    continue;
                }

                $back ??= $sample['time'];

                if (! $requireSustainedReturn || SoundLevels::SONG_END_SILENCE_SECONDS - 0.0001 <= $sample['time'] - $back) {
                    $confirmed = true;

                    break;
                }
            }

            $window = $back !== null ? $timeline?->windowAt($back) : null;

            if (! $confirmed || $timeline === null || $window === null || $timeline->classOf($window) !== SoundClass::Music) {
                return $found;
            }

            $from = $back;
        }

        return null;
    }

    /**
     * By when the classifier hears speech from a time: the time itself when its window holds speech,
     * the end of the next window when only that one does, or null.
     */
    private function speechHeardBy(?AudioTimeline $timeline, float $time): ?float
    {
        $window = $timeline?->windowAt($time);

        if ($timeline === null || $window === null || $timeline->windows[$window]['speech'] >= AudioTimeline::SPEECH_CUTOFF) {
            return $time;
        }

        return $window + 1 < $timeline->windowCount() && $timeline->windows[$window + 1]['speech'] >= AudioTimeline::SPEECH_CUTOFF
            ? (float) $timeline->windows[$window + 1]['end'] : null;
    }

    /**
     * The last gap no heard word sounds in, between the last sound and the bound.
     *
     * @param  list<array{start: float, end: float, word: string, window_start: float}>  $words  In time order
     * @return array{start: float, end: float}|null
     */
    private function lastGap(array $words, float $from, float $until): ?array
    {
        $frontier = $from;
        $gap = null;

        foreach ($words as $word) {
            if ($word['start'] >= $until) {
                break;
            }

            if ($word['start'] > $frontier) {
                $gap = ['start' => $frontier, 'end' => $word['start']];
            }

            $frontier = max($frontier, $word['end']);
        }

        return $frontier < $until ? ['start' => $frontier, 'end' => $until] : $gap;
    }
}
