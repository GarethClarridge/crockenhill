<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\WordEdges;

use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\Media\Audio\AudioTimeline;

/** A start whose first word the decode drew out over silence, put just before its sound. */
class SmearedStart
{
    /** Quiet this long parts two people's speech; a speaker's own pauses for breath are shorter. */
    private const PAUSE = 1.0;

    /** A sound this many decibels under the speech after it was said away from the microphone, and is no part of the item. */
    private const FAINT = 15.0;

    /**
     * How far a start may move on: to where the first strong speech began to sound, less the lead every spoken start
     * has. Quieter opening words run up to the strong one (960), so the sound is followed back to the last quiet. A sound
     * before that quiet may be an opening word too, where the classifier hears speech from it to the strong one. In a room
     * that is never quiet the start goes to the quietest point before the speech (1119).
     */
    public function boundBySound(OutputEdgeEvidence $evidence, SoundLevels $levels, float $from, float $to): float
    {
        $samples = $levels->between($from, $to);
        if ($samples === []) {
            return $from;
        }

        $timeline = $evidence->timeline();
        foreach ($samples as $sample) {
            if ($this->isStrongSpeech($levels, $timeline, $sample)) {
                return $this->opening($levels, $timeline, $from, $sample['time']);
            }
        }

        return $to;
    }

    /**
     * Where a start under a smeared word goes when no strong speech is heard before $word, the next word heard at speaking
     * pace. The smeared word was said just before it, in the same sound, so the start goes to where that sound began; a
     * word timed early, over silence, has the first sound after it (988). Null where nothing sounds from the word on.
     */
    public function beforeTheWord(OutputEdgeEvidence $evidence, SoundLevels $levels, float $from, float $word): ?float
    {
        $sounding = array_find($levels->between($word, INF), static fn (array $sample): bool => $sample['rms'] >= $levels->threshold);

        return $sounding === null ? null : $this->opening($levels, $evidence->timeline(), $from, $sounding['time']);
    }

    /** The start for speech heard at a time: where its sound began, or an earlier quiet word's, less the usual lead. */
    private function opening(SoundLevels $levels, ?AudioTimeline $timeline, float $from, float $time): float
    {
        $began = $levels->soundBegan($from, $time);
        if ($began === null) {
            return $levels->quietestBetween($from, $time) ?? $from;
        }
        $began = $levels->firstSoundRising($from, $this->speechRunsFrom($timeline, $from, $time), $began) ?? $began;

        // Not inside a breath or another sound just before the words (977), nor on its very onset, which clips it where it
        // is a quieter word of the opening (1233's "Our | preacher"): in the quiet before it.
        $lead = max($from, $began - EdgeTimings::FIRST_WORD_LEAD);
        $before = $levels->soundBegan($from, $lead);

        return match (true) {
            $before === null => $from,
            $before < $lead => $levels->quietestBetween(max($from, $before - EdgeTimings::FIRST_WORD_LEAD), $before) ?? $before,
            default => $before,
        };
    }

    /** @param  array{time: float, rms: float}  $sample */
    private function isStrongSpeech(SoundLevels $levels, ?AudioTimeline $timeline, array $sample): bool
    {
        if ($sample['rms'] < $levels->threshold + SoundLevels::ONSET_HEARD_ABOVE) {
            return false;
        }
        $window = $timeline?->windowAt($sample['time']);

        return $timeline === null || $window === null || $timeline->windows[$window]['speech'] >= AudioTimeline::SPEECH_CUTOFF;
    }

    /** Whether strong speech is heard between two times for as long as a sound must last to count. */
    private function speaksBetween(OutputEdgeEvidence $evidence, SoundLevels $levels, float $from, float $to): bool
    {
        $timeline = $evidence->timeline();
        $strong = array_values(array_filter($levels->between($from, $to), fn (array $sample): bool => $this->isStrongSpeech($levels, $timeline, $sample)));

        return $strong !== [] && end($strong)['time'] - $strong[0]['time'] >= SoundLevels::HEARD_SECONDS;
    }

    /** Where the unbroken stretch the classifier scores as speech at a time begins, or $from with nothing to say it is not speech. */
    private function speechRunsFrom(?AudioTimeline $timeline, float $from, float $time): float
    {
        $window = $timeline?->windowAt($time);
        if ($timeline === null || $window === null) {
            return $from;
        }
        while ($window > 0 && $timeline->windows[$window - 1]['speech'] >= AudioTimeline::SPEECH_CUTOFF) {
            $window--;
        }

        return max($from, $timeline->windows[$window]['start']);
    }

    /**
     * A start the decode drew one word across says nothing of where the speech begins, so the sound does (operator,
     * 25 December). Where the speech was already running, the start goes back to the pause before it: 15 November's
     * sermon was heard from "some very familiar verses", 5 s into its first sentence, all of it timed as " This". Where
     * only a faint word sounds and a pause follows, it goes on to the speech after the pause: that morning's family talk
     * opened on the end of " Gareth", called from across the room, before "Well, we've come to a short family talk". A
     * faint sound that outlasts the stretched word has other words in it, and is kept (1341's "And Alan, perhaps"). So is
     * one heard as speech in its own right: 1218's first "What is a Christian?", all of it timed as one word.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words  As decoded, the smear left in
     * @param  array{kind: 'kept'|'moved'|'unresolved', time: float, word_before: array<string, mixed>|null, word_after: array<string, mixed>|null, rule?: string}  $result
     * @return array{kind: 'kept'|'moved'|'unresolved', time: float, word_before: array<string, mixed>|null, word_after: array<string, mixed>|null, rule?: string}
     */
    public function whereTheSpeechBegins(OutputEdgeEvidence $evidence, array $words, array $result, float $time, float $floor): array
    {
        $index = array_find_key($words, static fn (array $word): bool => $word['end'] - $word['start'] > EdgeTimings::LONGEST_SPOKEN_WORD
            && $word['start'] < $time - EdgeTimings::SENTENCE_START_SLACK && $word['end'] > $time + EdgeTimings::SENTENCE_START_SLACK);
        $across = $index === null ? null : $words[$index];
        $levels = $across === null ? null : $evidence->levels();
        if ($levels === null) {
            return $result;
        }
        $sounds = $this->sounds($levels, $floor, $time);
        $at = array_find_key($sounds, static fn (array $sound): bool => $sound['end'] >= $time);
        if ($at === null) {
            return $result;
        }
        $sound = $sounds[$at];
        $begins = null;
        // The word may extend back through quiet, but not through another sound.
        // If it starts inside running speech, don't pull a preceding word into the opening.
        $previousSound = $sounds[$at - 1] ?? null;
        $previousWord = $words[$index - 1] ?? null;
        if ($sound['start'] < $time - EdgeTimings::FIRST_WORD_LEAD && $levels->quietBetween($floor, $sound['start'])
            && $across['start'] >= $floor && ($previousSound === null || $previousSound['end'] < $across['start'])
            && ($previousWord === null || $previousWord['end'] <= $sound['start'])) {
            $begins = $sound['start'];
        } elseif (isset($sounds[$at + 1]) && $sound['end'] <= $across['end'] + EdgeTimings::SENTENCE_START_SLACK
            && $sounds[$at + 1]['peak'] - $sound['peak'] >= self::FAINT && ! $this->speaksBetween($evidence, $levels, max($time, $sound['start']), $sound['end'])) {
            $begins = $sounds[$at + 1]['start'];
        }

        return $begins === null ? $result : [...$result, 'kind' => 'moved', 'time' => max($floor, $begins - EdgeTimings::FIRST_WORD_LEAD), 'rule' => 'speech_begins'];
    }

    /**
     * The stretches of sound from $from on, parted by {@see self::PAUSE} of quiet, as far as the one after the first still up at $time.
     *
     * @return list<array{start: float, end: float, peak: float}>
     */
    private function sounds(SoundLevels $levels, float $from, float $time): array
    {
        $sounds = [];
        foreach ($levels->between($from, INF) as $sample) {
            if ($sample['rms'] < $levels->threshold) {
                continue;
            }
            $last = array_key_last($sounds);
            if ($last === null || $sample['time'] - $sounds[$last]['end'] >= self::PAUSE) {
                if ($last !== null && $last > 0 && $sounds[$last - 1]['end'] >= $time) {
                    break;
                }
                $sounds[] = ['start' => $sample['time'], 'end' => $sample['time'], 'peak' => $sample['rms']];
            } else {
                $sounds[$last] = [...$sounds[$last], 'end' => $sample['time'], 'peak' => max($sounds[$last]['peak'], $sample['rms'])];
            }
        }

        return $sounds;
    }
}
