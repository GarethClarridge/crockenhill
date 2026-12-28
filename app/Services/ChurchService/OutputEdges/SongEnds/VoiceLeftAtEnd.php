<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SongEnds;

use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\PrepareOutputEdgeEvidence;
use App\Services\ChurchService\SongEndOutro;
use App\Services\ChurchService\SongTailLastLyric;
use App\Services\Media\Audio\AudioTimeline;

/** Talking left in a song's last sound, taken out of it. */
class VoiceLeftAtEnd
{
    public function __construct(
        private readonly SongEndOutro $songEndOutro,
        private readonly SongTailLastLyric $songTailLastLyric,
    ) {}

    /**
     * A song that ends at a silence keeps its cut, but voice left before it is taken out (journey 4, heard
     * 12-12: 3430 and 1725 kept "please sit down" under the dying outro). The stems are those banked for the
     * cut with the tail's window ({@see PrepareOutputEdgeEvidence}), so a later tail reading of the same end
     * reads the same separation. A last sung word its lyrics place is never taken out (E28).
     *
     * For cuts placed before a spoken line, use the separation already read for the tail.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>, instruments: array{disk: string, path: string}}|null  $tailStems
     * @param  array<string, mixed>|null  $decision
     * @return array<string, mixed>|null
     */
    public function without(OutputEdgeEvidence $evidence, float $end, float $start, ?string $lyrics, ?AudioTimeline $timeline, ?array $decision, ?array $tailStems): ?array
    {
        $reason = $decision['reason'] ?? null;
        $splitTail = $reason === EdgeReason::SongEndTailSpeechOnset->value && isset($decision['split_line']);
        $silence = $reason === EdgeReason::SongEndSilence->value && ! isset($decision['split_line']);
        if (! isset($decision['time']) || (! $silence && ! $splitTail) || isset($decision['voice_removal'])) {
            return $decision;
        }

        $cut = (float) $decision['time'];
        $stems = $splitTail ? $tailStems : $evidence->stems($cut, $end);
        if ($stems === null) {
            return $decision;
        }

        $outro = $this->songEndOutro;
        if ($splitTail) {
            if ($lyrics === null || trim($lyrics) === '') {
                return $decision;
            }
            $removal = $outro->voiceBeforeSpokenLine($stems, $cut, $decision['speech_onset'] ?? null,
                $evidence->decodedWindows(), $lyrics);
        } else {
            $removal = $outro->voiceLeftBeforeTheCut($stems, $cut);
        }
        if ($removal === null || $this->songTailLastLyric->singsBetween($evidence, $end, $removal['from'], $cut, $lyrics)) {
            return $decision;
        }
        $lyric = $this->songTailLastLyric->protect($evidence, $end, $cut, $cut - $removal['from'], $lyrics,
            $decision['speech_cue']['text'] ?? null, $timeline, $start);
        if ($lyric !== null) {
            $removal['from'] = max($removal['from'], $lyric['last_lyric']['end']);
        }

        return $removal['from'] < $cut - 1e-6 ? [...$decision, 'voice_removal' => $removal] : $decision;
    }

    /**
     * Talking taken out only from partway through is taken out from where it began ({@see SongEndOutro::talkingBeganBefore()}),
     * unless two decodes hear the song's own words there (E28). Without lyrics nothing tells the two apart.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, ...}|null  $stems
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    public function fromWhereItBegan(OutputEdgeEvidence $evidence, float $start, ?string $lyrics, array $decision, ?array $stems): array
    {
        $from = $decision['voice_removal']['from'] ?? null;
        if ($from === null || $stems === null || $lyrics === null || trim($lyrics) === '') {
            return $decision;
        }
        $began = $this->songEndOutro->talkingBeganBefore($stems, (float) $from);

        return $began === null || $began <= max($start, $decision['last_lyric']['end'] ?? 0.0)
            || $this->songTailLastLyric->heardSinging($evidence, $began, (float) $from, $lyrics)
            ? $decision : $this->songEndOutro->takenOutFrom($stems, $decision, $began);
    }

    /**
     * A planned song without the talking left in its last sound. Read once every rule that can move the end has: a removal
     * stops the later rules bringing the end back to the last music, and the song would run on into more talking (2261).
     * An end the operator set, or one still in question, is left alone.
     *
     * @param  array{segments: list<array{start_time: float, end_time: float}>, cue_edge_widening: list<array<string, mixed>>, audio_fade_out: float|null, ...<string, mixed>}  $plan
     * @return array{segments: list<array{start_time: float, end_time: float}>, cue_edge_widening: list<array<string, mixed>>, audio_fade_out: float|null, ...<string, mixed>}
     */
    public function inPlan(OutputEdgeEvidence $evidence, array $plan, ?string $lyrics): array
    {
        $key = EdgeDecision::indexIn($plan['cue_edge_widening'], 0, 'end');
        $entry = $key === null ? null : $plan['cue_edge_widening'][$key];
        $reason = EdgeReason::of($entry);
        if ($entry === null || count($plan['segments']) !== 1 || abs((float) $entry['time'] - $plan['segments'][0]['end_time']) > EdgeTimings::CUE_BOUNDARY_TOLERANCE
            || $reason?->isTheOperators() === true || $reason?->isUnresolved() === true || $reason === EdgeReason::OperatorEdgeRefused) {
            return $plan;
        }
        $prepared = PlannedSongEvidence::endCuts([$entry])[0];
        $without = $this->fromWhereItBegan($evidence, $plan['segments'][0]['start_time'], $lyrics, $entry,
            $evidence->stems($prepared['cut'], $prepared['tail_end'] ?? null));
        if ($without === $entry) {
            return $plan;
        }
        if (isset($without['fade_speech'])) {
            // The evidence stays where it was prepared: at the cut the first rules placed.
            $without['fade_speech']['time'] = SongEnding::cutBeforeTheMove($entry)['time'];
        }
        $end = (float) $without['time'];
        $plan['segments'][0]['end_time'] = $end;
        $plan['cue_edge_widening'] = EdgeDecision::amend($plan['cue_edge_widening'], 0, 'end', (float) $entry['original_time'], $end, EdgeReason::from($entry['reason']), $without);
        if (! isset($without['voice_removal'])) {
            unset($plan['cue_edge_widening'][$key]['voice_removal']);
        }

        return [...$plan, 'audio_fade_out' => $without['fade_out'] ?? null, 'audio_voice_removal' => $without['voice_removal'] ?? null];
    }
}
