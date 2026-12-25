<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SongEnds;

use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\ChurchService\SongEndOutro;
use App\Services\ChurchService\SongTailLastLyric;
use App\Services\ChurchService\SongTailSpeechOnset;
use App\Services\Media\Audio\AudioTimeline;

/** A song's end, by the rules in their one order. */
class SongEnd
{
    public function __construct(
        private readonly SongEndOutro $songEndOutro,
        private readonly SongTailLastLyric $songTailLastLyric,
        private readonly SoundDiesAway $soundDiesAway,
        private readonly TailSpeech $tailSpeech,
        private readonly VoiceLeftAtEnd $voiceLeftAtEnd,
    ) {}

    /**
     * Speech after a song belongs to the next item (operator, 2026-10-30, register E24): where the
     * first transcript line from the song's end opens in a window the classifier hears speech in,
     * even under the music, the song ends at that line, and the music still playing fades out under
     * the cut (E7). Under music a decoded first word smears over seconds, and the silence the end
     * rule finds comes after the speech: 1243 §3024 ran on through "Let's join together in prayer.
     * Let's pray." to the quiet after it. A line opening in music alone has not shown speech there
     * (1216 §2655's opens 6.5 s before it is said), so the end rule below stands; nor has a line
     * with no music near it (992 §163678's "together." ends a spoken sentence).
     *
     * The tail's agreed speech moves an end later only while no window between hears speech alone
     * ({@see SongTailSpeechOnset::crossesSpeech()}): one that does means the next item began before
     * the words agreed on, so the end before it stands as it was decided, not passed on to the rules
     * after the cut (1007 §1261, 1314 §3989; WP16 P1, 11-13).
     *
     * A tail cut never splits the next spoken line ({@see SongTailSpeechOnset::beforeSplitLine()}), and
     * the last-lyric guard runs on the cut that rule leaves, so a sung word it would cross is still
     * kept (1239 §165498).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}|null  $window  The window around the song's end
     * @return array<string, mixed>|null
     */
    public function place(OutputEdgeEvidence $evidence, array $cues, ?array $window, float $end, ?SoundLevels $levels, ?AudioTimeline $timeline, bool $requireSustainedReturn = true, float $start = 0.0, ?string $lyrics = null): ?array
    {
        $stems = null;
        $decision = $this->tailSpeech->before($evidence, $cues, $window, $end, $levels, $timeline, $requireSustainedReturn, $start, $lyrics, $stems);
        $decision = $this->voiceLeftAtEnd->without($evidence, $end, $start, $lyrics, $timeline, $decision, $stems);
        $outro = $this->songEndOutro;
        $direction = $decision !== null && $lyrics !== null && $outro->hasDirection($cues, $decision['time']);
        $longPause = EdgeReason::of($decision) === EdgeReason::SongEndFade && isset($decision['chosen_pause']['start'])
            && $decision['time'] - $decision['chosen_pause']['start'] >= SongEndOutro::WORDLESS_PAUSE;
        if (($direction || $longPause) && $stems === null && EdgeReason::of($decision)?->fadesIntoSpeech() === true) {
            $stems = $evidence->stems($decision['time']);
        }
        if ($decision === null || $stems === null || (! $direction && (($decision['fade_out'] ?? 0.0) <= 0.1 + 1e-6 || isset($decision['voice_removal'])))
            || EdgeReason::of($decision)?->endsAtSpeech() !== true) {
            return $decision === null ? null : $this->soundDiesAway->after($evidence, $end,
                $this->voiceLeftAtEnd->fromWhereItBegan($evidence, $start, $lyrics, $decision, $stems));
        }

        $earlier = $outro->beforeFadeSpeech($stems, $decision,
            $evidence->decodedWindows(), $lyrics, $cues);
        if (isset($earlier['fade_speech']['basis'])) {
            // A removal already in the plan can precede the new fade by several seconds.
            $from = $earlier['time'] - $earlier['fade_out'];
            if ($from <= $start || $outro->singingPastTheCut($stems, $earlier['time']) >= SongEndOutro::SINGING_PAST_THE_CUT
                || ($earlier['fade_speech']['basis'] === 'isolated_return'
                    && $this->songTailLastLyric->singsBetween($evidence, $end, $from, $decision['time'], $lyrics))) {
                $earlier = null;
            }
        }

        return $this->soundDiesAway->after($evidence, $end,
            $this->voiceLeftAtEnd->fromWhereItBegan($evidence, $start, $lyrics, $earlier ?? $decision, $stems));
    }
}
