<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Enums\ServiceSectionType;
use App\Models\ServiceSection;
use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\OutputPasses\DependentOpening;
use App\Services\ChurchService\OutputEdges\SoundLevels;

/**
 * E40 removes room noise after an independently attributed song. It does not
 * authorise extending a cut into another sound (3339). E36 still handles a
 * chord held across the cut, with evidence from the separated voice.
 *
 * @phpstan-import-type Trace from SongMusicTrace
 *
 * @phpstan-type Plan array{segments:list<array{start_time:float,end_time:float}>,cue_edge_widening:list<array<string,mixed>>,audio_fade_out:?float,audio_segments?:list<array{start_time:float,end_time:float}>|null,audio_voice_removal?:array{from:float,instruments:array{disk:string,path:string},instruments_start:float}|null,...}
 */
class SongMusicEdit
{
    /** E40 prefers the shorter of two acceptable endings when at least a second of room noise separates them. */
    private const float ROOM_NOISE_PREFERENCE = 1.0;

    /**
     * @param  Plan  $plan
     * @return Plan
     */
    public function apply(OutputEdgeEvidence $evidence, ServiceSection $section, array $plan): array
    {
        if (OutputEdgeAnswers::recordsOf($section) !== [] || ! $this->simple($plan)
            || $evidence->sustainedNotes() === null || $evidence->levels() === null || $evidence->timeline() === null) {
            return $plan;
        }

        $ownership = SongOwnership::window($evidence, $section);
        if ($ownership['from'] === null || $ownership['until'] === null) {
            return $plan;
        }

        $trace = SongMusicTrace::trace($evidence->sustainedNotes(), $evidence->timeline(), $evidence->levels(), $ownership['from'], $ownership['until'], isset($ownership['speech_onset']));
        if ($trace['status'] !== 'observed' && ! self::endOnly($trace)) {
            return $plan;
        }

        $edited = $this->place($plan, $trace, $evidence->levels());
        if ($edited['segments'][0]['start_time'] < $plan['segments'][0]['start_time']
            && $this->overlaps($evidence, $section, $edited['segments'][0]['start_time'], $plan['segments'][0]['start_time'])) {
            return $plan;
        }

        return $edited;
    }

    /** @param Trace $trace */
    private static function endOnly(array $trace): bool
    {
        return $trace['end_status'] === 'observed' && $trace['status'] === $trace['start_status']
            && in_array($trace['status'], ['possible_speech', 'conflicting_music'], true);
    }

    private function overlaps(OutputEdgeEvidence $evidence, ServiceSection $section, float $start, float $end): bool
    {
        foreach ($evidence->sections() as $other) {
            if ($other->id === $section->id || ! in_array($other->section_type, [ServiceSectionType::Song, ServiceSectionType::ShortTalk, ServiceSectionType::Sermon, ServiceSectionType::BibleReading], true)) {
                continue;
            }
            $answers = OutputEdgeAnswers::recordsOf($other);
            if (($answers['start']['time'] ?? (float) $other->start_time) < $end && ($answers['end']['time'] ?? (float) $other->end_time) > $start) {
                return true;
            }
        }

        return false;
    }

    /** @param Plan $plan */
    private function simple(array $plan): bool
    {
        if (count($plan['segments']) !== 1 || ! empty($plan['audio_segments']) || isset($plan['audio_voice_removal'])) {
            return false;
        }
        foreach ($plan['cue_edge_widening'] as $entry) {
            $reason = EdgeReason::of($entry);
            if ($reason?->isTheOperators() || $reason?->isUnresolved() || $reason === EdgeReason::OperatorEdgeRefused) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  Plan  $plan
     * @param  Trace  $trace
     * @return Plan
     */
    public function place(array $plan, array $trace, ?SoundLevels $levels = null): array
    {
        if (! $this->simple($plan)) {
            return $plan;
        }
        $span = $plan['segments'][0];
        $endOnly = self::endOnly($trace);
        $edit = SongMusicTrace::edit($trace, SongMusicEdges::LEAD, SongMusicEdges::TAIL, $plan['audio_fade_out'] ?? 0.0, $endOnly ? $span['start_time'] : null);
        if ($edit === null || $trace['decay'] === null || $span['start_time'] >= $trace['decay']
            || $span['end_time'] <= ($trace['attack'] ?? $trace['first']) || $edit['start'] >= $edit['end']) {
            return $plan;
        }
        if ($endOnly && $span['end_time'] - $edit['end'] < self::ROOM_NOISE_PREFERENCE) {
            return $plan;
        }
        foreach ($endOnly ? ['end'] : ['start', 'end'] as $edge) {
            $placed = $span[$edge.'_time'];
            $time = round($edit[$edge], 3);
            if ($time === $placed || ($edge === 'end' && $time > $placed)) {
                continue;
            }
            if ($edge === 'start' && $time < (DependentOpening::earliestStart($plan['cue_edge_widening'], 0) ?? 0.0)) {
                continue;
            }
            // E40 only chooses between endings. Keep a quiet opening if the move
            // would remove nothing clearly audible before the attack (3379).
            if ($edge === 'start' && $time > $placed && $levels !== null
                && ! array_any($levels->between($placed, $time), static fn (array $sample): bool => is_finite($sample['rms'])
                    && $sample['rms'] >= $levels->threshold + SoundLevels::ONSET_HEARD_ABOVE)) {
                continue;
            }
            $audit = $plan['cue_edge_widening'];
            $entry = $audit[EdgeDecision::indexIn($audit, 0, $edge) ?? -1] ?? [];
            if ($edge === 'end' && max($entry['last_lyric']['end'] ?? 0.0, $entry['last_note']['stops'] ?? 0.0) > $time - $edit['fade']) {
                continue;
            }
            $reason = $edge === 'end' ? EdgeReason::SongEndNoMusicLeft
                : ($time < $placed ? EdgeReason::SongStartMusicIntroduction : EdgeReason::SongStartBeforeAnyMusic);
            $extra = ['song_music_edge' => [
                ...($entry['song_music_edge'] ?? ['placed_time' => $placed, 'placed_reason' => $entry['reason'] ?? null, 'placed_fade_out' => $entry['fade_out'] ?? null]),
                'music_time' => $time,
            ], 'music_trace' => $trace];
            if ($edge === 'end' && $plan['audio_fade_out'] !== null) {
                $extra['fade_out'] = $plan['audio_fade_out'] = round($edit['fade'], 3);
            }
            $span[$edge.'_time'] = $time;
            $plan['segments'] = [$span];
            $plan['cue_edge_widening'] = EdgeDecision::amend($audit, 0, $edge, $placed, $time, $reason, $extra);
        }

        return $plan;
    }
}
