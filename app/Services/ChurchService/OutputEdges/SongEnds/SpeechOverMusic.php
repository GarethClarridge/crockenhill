<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SongEnds;

use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\ChurchService\SongTailSpeechOnset;
use App\Services\ChurchService\TranscriptCueEvidence;
use App\Services\Media\Audio\AudioTimeline;

/** A song's end where speech starts over its last music. */
class SpeechOverMusic
{
    /**
     * The classifier's speech score from which the window a transcript line opens in holds speech
     * over a song's last music. The five song ends heard right at the line's start with the fade
     * opened in windows of 0.25–0.49; the lines that open before anyone speaks (1012, 1111, 1216),
     * in 0.00–0.08. Over the round, any value from 0.1 to 0.25 moves the same ruled ends.
     */
    private const SPEECH_OVER_MUSIC = 0.2;

    /**
     * The classifier's music score from which that speech is over music, in the window the line
     * opens in or the one before it (the music can stop as a window ends: 971, 1259, 1363, 0.60–0.69
     * before). Every moved end has at least 0.22 (1104); 992 §163678, a song section of the leader
     * reading the words with the recording ending before the singing, has 0.02.
     */
    private const MUSIC_UNDER_SPEECH = 0.2;

    public function __construct(
        private readonly SilenceOrSpeech $silenceOrSpeech,
        private readonly SongFade $songFade,
        private readonly SungWords $sungWords,
    ) {}

    /**
     * The song's end from its transcript lines, levels and classifier, before the tail's
     * overlapping decodes are asked where speech starts ({@see SongTailSpeechOnset}).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}|null  $window
     * @return array<string, mixed>|null
     */
    public function place(OutputEdgeEvidence $evidence, array $cues, ?array $window, float $end, ?SoundLevels $levels, ?AudioTimeline $timeline, bool $requireSustainedReturn): ?array
    {
        $decision = $this->silenceOrSpeech->place($evidence, $cues, $window, $end, $levels, $timeline, $requireSustainedReturn);
        $line = $decision !== null ? $this->speechOverMusic($cues, $end, $timeline) : null;

        if ($line === null || $decision['time'] <= $line['start'] + EdgeTimings::CUE_BOUNDARY_TOLERANCE) {
            return $decision;
        }

        $lastSound = $end;
        $words = $window !== null ? DecodedWords::withWindow($evidence->decode($window)['words'], $window) : [];

        foreach ($words as $word) {
            if ($word['end'] <= $line['start'] && $this->sungWords->isSung($word, $timeline)) {
                $lastSound = max($lastSound, $word['end']);
            }
        }

        return ['time' => $line['start'], 'chosen_pause' => null, 'word_before' => null, 'word_after' => null,
            'reason' => EdgeReason::SongEndSpeechOverMusic->value, 'speech_cue' => $line, 'fade_out' => $this->songFade->length($line['start'], $lastSound)];
    }

    /**
     * The first transcript line from a song's end, where the window it opens in holds speech and
     * music is still playing there or in the window before.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array{start: float, end: float, text: string}|null
     */
    private function speechOverMusic(array $cues, float $end, ?AudioTimeline $timeline): ?array
    {
        if ($timeline === null) {
            return null;
        }

        $after = array_values(array_filter($cues, static fn (array $cue): bool => $cue['start'] >= $end - EdgeTimings::SONG_END_LEAD
            && $cue['start'] <= $end + EdgeTimings::SONG_END_REACH && TranscriptCueEvidence::hasWords($cue)));
        usort($after, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $window = $after !== [] ? $timeline->windowAt($after[0]['start']) : null;
        if ($window === null || $timeline->windows[$window]['speech'] < self::SPEECH_OVER_MUSIC) {
            return null;
        }
        $music = max($timeline->windows[$window]['music'], $window > 0 ? $timeline->windows[$window - 1]['music'] : 0.0);

        return $music >= self::MUSIC_UNDER_SPEECH ? $after[0] : null;
    }
}
