<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SongEnds;

use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\ChurchService\SongEndOutro;
use App\Services\ChurchService\SongEndSpokenWords;
use App\Services\ChurchService\SongTailLastLyric;
use App\Services\ChurchService\SongTailSpeechOnset;
use App\Services\Media\Audio\AudioTimeline;

/** A song's end where overlapping decodes of its tail agree speech starts inside it. */
class TailSpeech
{
    public function __construct(
        private readonly AgreedSpeech $agreedSpeech,
        private readonly SongEndOutro $songEndOutro,
        private readonly SongEndSpokenWords $songEndSpokenWords,
        private readonly SongTailLastLyric $songTailLastLyric,
        private readonly SongTailSpeechOnset $songTailSpeechOnset,
        private readonly SpeechOverMusic $speechOverMusic,
    ) {}

    /**
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}|null  $window
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>, instruments: array{disk: string, path: string}}|null  $stems  Only the stems the existing evidence path selects
     * @return array<string, mixed>|null
     */
    public function before(OutputEdgeEvidence $evidence, array $cues, ?array $window, float $end, ?SoundLevels $levels, ?AudioTimeline $timeline, bool $requireSustainedReturn, float $start, ?string $lyrics, ?array &$stems = null): ?array
    {
        $decision = $this->speechOverMusic->place($evidence, $cues, $window, $end, $levels, $timeline, $requireSustainedReturn);
        $onset = $this->songTailSpeechOnset;
        $located = $onset->locate($evidence, $end, $decision['time'] ?? $end, $timeline, $start, $lyrics);

        if ($located === null) {
            // The evidence at this cut is asked for here: a line below can still move the cut, and what is asked for a
            // planned song is asked at the cut it ends with ({@see PlannedSongEvidence}, #1524).
            $this->agreedSpeech->ask($evidence, $decision, $timeline);
            $agreed = $evidence->unasked(function () use ($evidence, $decision, $timeline, $lyrics, $cues, &$stems): ?array {
                return $this->agreedSpeech->before($evidence, $decision, $timeline, $lyrics, $cues, $stems);
            });

            return $this->beforeSplitLine($evidence, $end, $start, $cues, $lyrics, $timeline, $agreed);
        }
        $tail = $located['time'];
        // Speech alone before the agreed words: the next item has begun, so the end before it stands
        // (WP16 P1) — unless that end would cut a held last sung word its lyrics place (E28).
        if ($decision !== null && $timeline !== null && $onset->crossesSpeech($timeline, (float) $decision['time'], $tail)
            && $this->songTailLastLyric->protect($evidence, $end, (float) $decision['time'], 0.0, $lyrics,
                $decision['speech_cue']['text'] ?? null, $timeline, $start) === null) {
            return $decision;
        }
        // E29 also reads a tail's outro, at the stable cut that evidence preparation uses (WP19 R3).
        $stemsCut = (float) ($decision['time'] ?? $end);
        $stems = $evidence->stems($stemsCut, $end);
        $ending = $stems === null ? null : $this->songEndOutro->ending($stems, $located['speech_onset'], $stemsCut,
            $this->songEndSpokenWords->evidence($evidence, $lyrics, $cues, $decision['speech_cue']['text'] ?? null, $timeline));
        $proposed = $ending['time'] ?? $tail;
        // No ending, including an E29 ending, may split the next spoken line (WP19 R4).
        $split = $onset->beforeSplitLine($evidence, $end, $proposed, $cues, $lyrics, $start);
        if ($split !== null) {
            $ending = null;
        }
        $cut = $split['time'] ?? $proposed;
        $fade = $ending['fade_out'] ?? EdgeTimings::SONG_END_FADE_MIN;
        // E28 protects the word from both the fade and removal of the voice, after the line rule.
        $protectedFade = max($fade, $cut - ($ending['voice_removal']['from'] ?? $cut));
        $lyric = $this->songTailLastLyric->protect($evidence, $end, $cut, $protectedFade, $lyrics,
            $decision['speech_cue']['text'] ?? null, $timeline, $start);

        if ($lyric !== null) {
            $lyric['fade_out'] = min($lyric['fade_out'], $lyric['time'] - ($cut - $fade));
            if (isset($ending['voice_removal'])) {
                $ending['voice_removal']['from'] = max($ending['voice_removal']['from'], $lyric['last_lyric']['end']);
            }
        }

        return [...($ending ?? []), 'time' => $lyric['time'] ?? $cut, 'chosen_pause' => null, 'word_before' => null, 'word_after' => null,
            'reason' => EdgeReason::SongEndTailSpeechOnset->value, 'speech_cue' => $decision['speech_cue'] ?? null,
            'replaced' => $decision === null ? null : ['time' => $decision['time'], 'reason' => $decision['reason']],
            'fade_out' => $lyric['fade_out'] ?? $fade, 'speech_onset' => $located['speech_onset'],
            ...($split === null ? [] : ['split_line' => $split]),
            ...($lyric === null ? [] : ['last_lyric' => $lyric['last_lyric'], 'tail_cut' => $cut])];
    }

    /**
     * An end the tail onset did not place keeps the line rule a tail end keeps (WP19 R4, E32): no
     * speech under a song's end. 1304 §3875 (12-01): the leader's "Do you please sit down?" is the
     * section's own last line, said over the final chord; the end was placed from the speech after
     * it, and the outro's silence cut inside "please". Moved before the line, the song drops that
     * outro reading, fades over {@see EdgeTimings::SONG_END_FADE_MIN} as a moved tail end does, and still
     * keeps a last sung word the move would cross ({@see SongTailLastLyric}).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array<string, mixed>|null  $decision
     * @return array<string, mixed>|null
     */
    private function beforeSplitLine(OutputEdgeEvidence $evidence, float $end, float $start, array $cues, ?string $lyrics, ?AudioTimeline $timeline, ?array $decision): ?array
    {
        $split = $decision === null ? null : $this->songTailSpeechOnset->beforeSplitLine($evidence, $end, (float) $decision['time'], $cues, $lyrics, $start);
        if ($split === null) {
            return $decision;
        }
        $lyric = $this->songTailLastLyric->protect($evidence, $end, $split['time'], EdgeTimings::SONG_END_FADE_MIN, $lyrics,
            $decision['speech_cue']['text'] ?? null, $timeline, $start);
        $outro = ['song_end_outro', 'speech', 'last_sung', 'outro_end', 'noise', 'voice_removal'];

        return [...array_diff_key($decision, array_flip($outro)), 'time' => $lyric['time'] ?? $split['time'],
            'fade_out' => $lyric['fade_out'] ?? EdgeTimings::SONG_END_FADE_MIN, 'split_line' => $split,
            ...($lyric === null ? [] : ['last_lyric' => $lyric['last_lyric'], 'tail_cut' => $split['time']])];
    }
}
