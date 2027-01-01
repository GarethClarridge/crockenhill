<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SongEnds;

use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\SongEndOutro;
use App\Services\ChurchService\SongEndSpeechOnset;
use App\Services\ChurchService\SongEndSpokenWords;
use App\Services\Media\Audio\AudioTimeline;

/** A song's end where overlapping decodes, or the separated voice, say the speech after it starts. */
class AgreedSpeech
{
    public function __construct(
        private readonly SongEndOutro $songEndOutro,
        private readonly SongEndSpeechOnset $songEndSpeechOnset,
        private readonly SongEndSpokenWords $songEndSpokenWords,
        private readonly SongFade $songFade,
    ) {}

    /**
     * Asks for what {@see self::before()} reads at a cut: its overlapping decodes, and its separated voice. Nothing where
     * the rule does not apply, or the music has stopped at the cut and the rule would leave it whatever they say.
     *
     * @param  array<string, mixed>|null  $decision
     */
    public function ask(OutputEdgeEvidence $evidence, ?array $decision, ?AudioTimeline $timeline): void
    {
        if ($timeline === null || ! $this->applies($decision) || ! $this->songEndSpeechOnset->musicPlaysAfter((float) $decision['time'], $timeline)) {
            return;
        }

        $evidence->ask($this->songEndSpeechOnset->windows((float) $decision['time'], $evidence->duration));
        $evidence->stems($decision['time']);
    }

    /**
     * @param  array<string, mixed>|null  $decision
     *
     * @phpstan-assert-if-true array<string, mixed> $decision
     */
    private function applies(?array $decision): bool
    {
        return EdgeReason::of($decision)?->fadesIntoSpeech() === true && isset($decision['last_sound']);
    }

    /**
     * A song faded into speech keeps everything up to the speech's first word (operator, 11-07):
     * the edge decode stretches that word back over the outro's last note, so the cut before it
     * fades the note out. Overlapping aligned decodes on the cut place the speech ({@see SongEndSpeechOnset}).
     *
     * With the cut's separated voice and instruments banked, the song ends as its outro does
     * ({@see SongEndOutro}, E29): at a silence before the talking, or, with talking over the outro,
     * when the outro has died away, the talking taken out and the sound faded from the last sung word.
     * Where they find no such ending, the cut stands: agreement can start on a later part of the next
     * item, and agreed words alone do not show that its first ones were not said (1138 §2124, 11-13:
     * the move kept "Phil is going to come and bring our Bible reading"; E24).
     * Without them, the song ends just before the speech, fading from the last sung sound (E7).
     *
     * With no speech agreed, the song may still carry on past the cut (1780, heard 11-09): while the
     * music plays just after the cut, the voice track finds the talking, and an outro that dies
     * before it ends the song there ({@see SongEndOutro::endingFromTheVoiceTrack()}).
     *
     * @param  array<string, mixed>|null  $decision
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>, instruments: array{disk: string, path: string}}|null  $stems
     * @return array<string, mixed>|null
     */
    public function before(OutputEdgeEvidence $evidence, ?array $decision, ?AudioTimeline $timeline, ?string $lyrics, array $cues, ?array &$stems = null): ?array
    {
        if (! $this->applies($decision)) {
            return $decision;
        }

        $onset = $this->songEndSpeechOnset->onset($evidence, $decision['time'], $timeline);

        if ($onset === null) {
            return $this->beforeVoiceTrackTalking($evidence, $decision, $timeline, $lyrics, $cues, $stems);
        }
        $replaced = ['reason' => EdgeReason::SongEndAgreedSpeechOnset->value, 'replaced' => ['time' => $decision['time'], 'reason' => $decision['reason']], 'speech_onset' => $onset];
        $stems = $evidence->stems($decision['time']);
        $ending = $stems === null ? null : $this->songEndOutro->ending($stems, $onset, $decision['time'],
            $this->songEndSpokenWords->evidence($evidence, $lyrics, $cues, $decision['speech_cue']['text'] ?? null, $timeline));
        if ($ending !== null) {
            return [...$decision, ...$ending, ...$replaced];
        }
        if ($stems !== null) {
            return $decision;
        }
        $later = $onset - SongEndSpeechOnset::LEAD;

        return [...$decision, 'time' => $later, ...$replaced, 'fade_out' => $this->songFade->length($later, $decision['last_sound'])];
    }

    /**
     * @param  array<string, mixed>  $decision
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>, instruments: array{disk: string, path: string}}|null  $stems
     * @return array<string, mixed>
     */
    private function beforeVoiceTrackTalking(OutputEdgeEvidence $evidence, array $decision, ?AudioTimeline $timeline, ?string $lyrics, array $cues, ?array &$stems = null): array
    {
        if ($timeline === null || ! $this->songEndSpeechOnset->musicPlaysAfter($decision['time'], $timeline)) {
            return $decision;
        }
        $stems = $evidence->stems($decision['time']);
        $ending = $stems === null ? null : $this->songEndOutro->endingFromTheVoiceTrack($stems, $decision['time'],
            $this->songEndSpokenWords->evidence($evidence, $lyrics, $cues, $decision['speech_cue']['text'] ?? null, $timeline));

        return $ending === null ? $decision : [...$decision, ...$ending, 'reason' => EdgeReason::SongEndVoiceTrackTalking->value,
            'replaced' => ['time' => $decision['time'], 'reason' => $decision['reason']]];
    }
}
