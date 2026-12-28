<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Actions\HoldSectionForContentReview;
use App\Actions\TrimSermonLeadingQuiet;
use App\Data\ChurchServiceTranscript;
use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\OutputPasses;
use App\Services\ChurchService\OutputEdges\OutputPasses\OperatorEdges;
use App\Services\ChurchService\OutputEdges\OutputPasses\UnresolvedIntervals;
use App\Services\ChurchService\OutputEdges\OutputToPlan;
use App\Services\ChurchService\OutputEdges\SongEndPlanner;
use App\Services\ChurchService\OutputEdges\SongEnds\PlannedSongEvidence;
use App\Services\ChurchService\OutputEdges\SongEnds\VoiceLeftAtEnd;
use App\Services\ChurchService\OutputEdges\SongStartPlanner;
use App\Services\ChurchService\OutputEdges\SpokenEndPlanner;
use App\Services\ChurchService\OutputEdges\SpokenEnds\ClosingSongAnnouncement;
use App\Services\ChurchService\OutputEdges\SpokenEnds\SermonBesideSong;
use App\Services\ChurchService\OutputEdges\SpokenStartPlanner;
use App\Services\ChurchService\OutputEdges\WordEdges\SplitJoin;
use App\Services\Media\Audio\AudioTimeline;
use App\Services\Media\Audio\LeadingQuietAssessment;
use Throwable;

/**
 * Where each output is cut: its edges put in measured word pauses, or around whole lines where no word was decoded.
 *
 * This is the entry point and holds no rule. A planner for each kind of edge places it ({@see SongStartPlanner},
 * {@see SongEndPlanner}, {@see SpokenStartPlanner}, {@see SpokenEndPlanner}), and {@see OutputPasses} then judges the
 * output's edges together. Each states the order of its rules, and each rule is a class of its own.
 */
class CueSafeExtractionPlan
{
    /** Where an operator's answers to refused edges are kept on the run. */
    public const EDGE_ANSWERS_KEY = 'unresolved_edge_answers';

    /**
     * A section's own output: the section, or a talk with the reading it is answered to go with
     * ({@see TalkReadingPairing}), one span per section. The reading takes the pause before the
     * talk, so the two meet and play straight through, as a sermon's silent joins do. A talk's or song's
     * output takes the operator's start and end ({@see OutputEdgeAnswers}).
     *
     * @return array{segments: list<array{start_time: float, end_time: float}>, audio_segments?: list<array{start_time: float, end_time: float}>|null, cue_edge_widening: list<array<string, mixed>>, audio_fade_out: float|null, audio_voice_removal?: array{from: float, instruments: array{disk: string, path: string}, instruments_start: float}|null, dead_feed_excisions?: list<array<string, mixed>>, dead_feed_input_identity?: string, unresolved_intervals?: list<array{interval: array{0: float, 1: float}, section_id: int}>}
     */
    public function forSection(ServiceSection $section, ?ChurchServiceTranscript $transcript = null, ?OutputEdgeEvidence $evidence = null): array
    {
        $evidence ??= OutputEdgeEvidence::of($section->processingLog, $transcript);

        return $evidence->once('plan '.serialize([$section->id, $section->start_time, $section->end_time]), fn (): array => $this->planSection($section, $evidence));
    }

    /**
     * @return array{segments: list<array{start_time: float, end_time: float}>, audio_segments?: list<array{start_time: float, end_time: float}>|null, cue_edge_widening: list<array<string, mixed>>, audio_fade_out: float|null, audio_voice_removal?: array{from: float, instruments: array{disk: string, path: string}, instruments_start: float}|null, dead_feed_excisions?: list<array<string, mixed>>, dead_feed_input_identity?: string, unresolved_intervals?: list<array{interval: array{0: float, 1: float}, section_id: int}>}
     */
    private function planSection(ServiceSection $section, OutputEdgeEvidence $evidence): array
    {
        $sections = app(TalkReadingPairing::class)->sectionsCut($section, $evidence->sections(...));
        $spans = [];

        foreach ($sections as $index => $part) {
            $next = $sections[$index + 1] ?? null;
            $spans[] = ['start_time' => (float) $part->start_time, 'end_time' => $next === null ? (float) $part->end_time : (float) $next->start_time];
        }

        $plan = $this->forSpans(
            $evidence,
            $spans,
            songEnds: $section->section_type === ServiceSectionType::Song,
            edgeAnswers: in_array($section->section_type, [ServiceSectionType::ShortTalk, ServiceSectionType::Song], true) ? OutputEdgeAnswers::of($section, $sections) : null,
            songLyrics: $section->section_type === ServiceSectionType::Song ? $evidence->lyricsOf($section) : null,
            talkEnd: array_last($sections)?->section_type === ServiceSectionType::ShortTalk,
        );
        if ($section->section_type === ServiceSectionType::Song) {
            $plan = app(SongMusicEdit::class)->apply($evidence, $section, $plan);

            return isset(OutputEdgeAnswers::recordsOf($section)['end']) ? $plan : app(VoiceLeftAtEnd::class)->inPlan($evidence, $plan, $evidence->lyricsOf($section));
        }
        if (! in_array($section->section_type, [ServiceSectionType::Sermon, ServiceSectionType::ShortTalk], true)) {
            return $plan;
        }
        if ($section->section_type === ServiceSectionType::ShortTalk) {
            $plan = [...$plan, ...$this->startingAtTheVoice($evidence, $plan['segments'], $plan['cue_edge_widening'], $plan['unresolved_intervals'] ?? [])];
        }
        $excision = app(DeadFeedExcision::class)->excise($evidence->deadFeed(), $sections, $plan['segments']);

        return [...$plan, ...$excision, 'dead_feed_input_identity' => $evidence->deadFeedInputIdentity()];
    }

    /**
     * A talk that opens on a long near-silence starts a second ahead of the voice, by the rule a sermon's cut follows
     * ({@see TrimSermonLeadingQuiet}). It is part of a talk's plan, not a step after it, because every
     * check on a talk's media compares it with this plan. A start the operator set stays, and so does speech nobody could
     * transcribe.
     *
     * @param  list<array{start_time: float, end_time: float}>  $segments
     * @param  list<array<string, mixed>>  $audit
     * @param  list<array{interval: array{0: float, 1: float}, section_id: int}>  $unresolved  The plan's `unresolved_intervals`
     * @return array{segments: list<array{start_time: float, end_time: float}>, cue_edge_widening: list<array<string, mixed>>}
     */
    private function startingAtTheVoice(OutputEdgeEvidence $evidence, array $segments, array $audit, array $unresolved): array
    {
        $first = $segments[0] ?? null;
        $levels = $first === null ? null : $evidence->levels();
        if ($first === null || $levels === null || array_any($audit, static fn (array $entry): bool => $entry['edge'] === 'start'
            && $entry['span_index'] === 0 && EdgeReason::of($entry)?->isTheOperators() === true)) {
            return ['segments' => $segments, 'cue_edge_widening' => $audit];
        }
        $quiet = app(LeadingQuietAssessment::class)->assess($levels->samples, $first['start_time'], $first['end_time'], $evidence->recordedCues(), array_column($unresolved, 'interval'));
        if ($quiet['new_start'] === null) {
            return ['segments' => $segments, 'cue_edge_widening' => $audit];
        }
        $audit[] = EdgeDecision::placed(0, 'start', $first['start_time'], $quiet['new_start'], EdgeReason::TalkLeadingQuiet,
            [...EdgeDecision::NO_WORDS, 'leading_quiet' => $quiet])->toArray();

        return ['segments' => [['start_time' => $quiet['new_start'], 'end_time' => $first['end_time']], ...array_slice($segments, 1)], 'cue_edge_widening' => $audit];
    }

    /**
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  bool  $songEnds  Each span is a song: its end runs on to silence or the next speech
     * @param  bool  $sermonEnd  The last span ends a sermon output: beside a song it ends where the banked introduction answer says (K16, {@see SermonSongIntroductionCheck})
     * @param  OutputEdgeAnswers|null  $edgeAnswers  The operator's start and end for this output, applied after every edge rule
     * @param  ChurchServiceTranscript|null  $transcript  Read-only candidate evidence; never installs a transcript on the run
     * @param  string|null  $songLyrics  The song's own lyrics, which protect its last sung word from the tail cut ({@see SongTailLastLyric})
     * @param  bool  $talkEnd  The last span ends a talk, which stops before a bare song announcement ({@see ClosingSongAnnouncement})
     * @return array{segments: list<array{start_time: float, end_time: float}>, audio_segments: list<array{start_time: float, end_time: float}>|null, cue_edge_widening: list<array<string, mixed>>, audio_fade_out: float|null, audio_voice_removal?: array{from: float, instruments: array{disk: string, path: string}, instruments_start: float}|null, ended_before: list<array{start_time: float, end_time: float}>, unresolved_intervals?: list<array{interval: array{0: float, 1: float}, section_id: int}>} `audio_segments`: a video run's MP3 spans where J4 splits a join the video keeps whole (J4b), else null; `ended_before`: the trailing parts a K16 end falls before, left out of the output; `audio_voice_removal`: where the song's voice gives way to its separated instruments (E29); `unresolved_intervals`: untranscribed speech the final spans must hold between them, there only when there is some ({@see UnresolvedIntervals::required()})
     */
    public function forSpans(MediaProcessingLog|OutputEdgeEvidence $run, array $spans, bool $songEnds = false, bool $sermonEnd = false, ?OutputEdgeAnswers $edgeAnswers = null, ?ChurchServiceTranscript $transcript = null, ?string $songLyrics = null, ?bool $splitJoins = null, bool $talkEnd = false): array
    {
        $evidence = OutputEdgeEvidence::of($run, $transcript);
        $cues = $evidence->cues();
        $levels = $songEnds ? $evidence->levels() : null;
        $timeline = $songEnds || $sermonEnd ? $evidence->timeline() : null;
        $besideSong = $sermonEnd ? app(SermonBesideSong::class)->read($evidence, $cues, $spans) : ['spans' => $spans, 'kept_lines' => [], 'ended_before' => []];
        $output = new OutputToPlan($evidence, $cues, composedSpans: $spans, spans: $besideSong['spans'], songEnds: $songEnds, sermonEnd: $sermonEnd,
            audioOnly: ! $songEnds && ($splitJoins ?? ! $evidence->requiresMainVideo()), levels: $levels, timeline: $timeline, lyrics: $songLyrics, keptLines: $besideSong['kept_lines'], talkEnd: $talkEnd);

        $this->askAtEdges($evidence, $spans, $songEnds);

        // Each part's start before its end, which a song's end is read against.
        $planners = $songEnds ? ['start' => app(SongStartPlanner::class), 'end' => app(SongEndPlanner::class)]
            : ['start' => app(SpokenStartPlanner::class), 'end' => app(SpokenEndPlanner::class)];
        $placed = $output->spans;
        $audit = [];
        foreach ($placed as $index => $span) {
            foreach ($planners as $edge => $planner) {
                $decision = $planner->plan($output, $index, $span);
                if ($decision !== null) {
                    $span[$edge.'_time'] = $decision->time;
                    $audit[] = $decision->toArray();
                }
            }
            $placed[$index] = $span;
        }

        $segments = $this->merged(app(OutputPasses::class)->apply($output, $placed, $audit, $edgeAnswers));
        $ending = $songEnds ? array_find($audit, static fn (array $entry): bool => ($entry['span_index'] ?? null) === array_key_last($output->spans)
            && $entry['edge'] === 'end' && (isset($entry['fade_out']) || isset($entry['voice_removal']))) : null;

        $plan = ['segments' => $segments, 'cue_edge_widening' => $audit, 'audio_fade_out' => $ending['fade_out'] ?? null,
            'audio_voice_removal' => $ending['voice_removal'] ?? null, 'ended_before' => $besideSong['ended_before'], 'audio_segments' => null];
        $unresolved = $songEnds ? [] : app(UnresolvedIntervals::class)->required($evidence, $output->spans, $audit);
        $plan = $unresolved === [] ? $plan : [...$plan, 'unresolved_intervals' => $unresolved];

        if ($songEnds) {
            app(PlannedSongEvidence::class)->ask($evidence, $plan);
        }

        // J4b: a video keeps its touching parts whole, but its MP3 is split where J4 would split an audio-only run.
        if ($splitJoins === null && ! $songEnds && ! $output->audioOnly && app(SplitJoin::class)->any($evidence, $output->spans)) {
            $plan['audio_segments'] = app(SplitJoin::class)->audioSegments($evidence, $plan['segments'], fn (): array => $this->forSpans(
                $evidence, $spans, sermonEnd: $sermonEnd, edgeAnswers: $edgeAnswers, songLyrics: $songLyrics, splitJoins: true, talkEnd: $talkEnd,
            )['segments']);
        }

        return $plan;
    }

    /**
     * Asks for the words around every edge of an output, and before each spoken start (J2), whether or not a rule goes on to
     * read them: the rules also read whatever words are banked nearby.
     *
     * @param  list<array{start_time: float, end_time: float}>  $spans
     */
    public function askAtEdges(OutputEdgeEvidence $evidence, array $spans, bool $songEnds = false): void
    {
        $cues = $evidence->cues();

        foreach ($spans as $span) {
            $evidence->askAround($cues, $span['start_time'], spokenStart: ! $songEnds);
            $evidence->askAround($cues, $span['end_time']);
            $evidence->ask($songEnds ? [] : [$evidence->leadInWindow($cues, $span['start_time'])]);
        }
    }

    /**
     * Parts widened into each other, as one. Parts that only meet stay apart: the video plays through the join, while
     * each part's sound is treated as its own (Codex review, 2026-10-13).
     *
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @return list<array{start_time: float, end_time: float}>
     */
    private function merged(array $spans): array
    {
        $merged = [];
        foreach ($spans as $span) {
            $last = array_key_last($merged);
            if ($last !== null && $span['start_time'] < $merged[$last]['end_time'] - 0.001) {
                $merged[$last] = ['start_time' => $merged[$last]['start_time'], 'end_time' => max($merged[$last]['end_time'], $span['end_time'])];

                continue;
            }
            $merged[] = $span;
        }

        return $merged;
    }

    /** The run's classifier timeline, or null when it has none or it cannot be read. */
    public function audioTimeline(MediaProcessingLog|OutputEdgeEvidence $run): ?AudioTimeline
    {
        $evidence = OutputEdgeEvidence::of($run);

        return $evidence->timeline();
    }

    /**
     * The identity an answer to a refused edge is given on: the edge, why it was refused, where the
     * evidence put it, the output it is an edge of, and the evidence around it. An answer applies
     * only where all five match (Codex review, 2026-10-07): new evidence that lands on the same
     * times is not what the operator heard, and an answer about one output's edge says nothing
     * about the same edge in another.
     *
     * @param  array<string, mixed>  $entry  A `cue_edge_widening` entry
     */
    public static function edgeAnswerKey(array $entry): string
    {
        return sprintf('%s|%s|%.2f|%.2f|%s|%s', $entry['edge'] ?? '', $entry['unresolved_reason'] ?? $entry['reason'] ?? '',
            (float) ($entry['proposed_time'] ?? $entry['time'] ?? 0.0), (float) ($entry['original_time'] ?? 0.0),
            $entry['output'] ?? '', $entry['evidence'] ?? '');
    }

    /**
     * The operator's edges a plan could not apply, with the reason the planner gave
     * ({@see OperatorEdges::apply()}): the plan is not cut until each is changed or cleared.
     *
     * @param  list<array<string, mixed>>  $audit  a plan's `cue_edge_widening`
     * @return list<array{span_index: int, edge: string, refusal: string, section_id: int|null}>
     */
    public static function refusedOperatorEdges(array $audit): array
    {
        return array_values(array_map(
            static fn (array $entry): array => ['span_index' => (int) $entry['span_index'], 'edge' => (string) $entry['edge'],
                'refusal' => (string) ($entry['refusal'] ?? ''), 'section_id' => is_int($entry['operator_edge']['section_id'] ?? null) ? $entry['operator_edge']['section_id'] : null],
            array_filter($audit, static fn (array $entry): bool => EdgeReason::of($entry) === EdgeReason::OperatorEdgeRefused),
        ));
    }

    /**
     * The edges a plan could not place: an ambiguous cue anchor, whose cut keeps every occurrence
     * the cue might start or end with, so nothing of the cue is dropped, and a song end whose
     * speech onset is not established ({@see EdgeReason::SongEndUnresolved}). Whether the cut is right
     * is a question; a consumer must not execute the plan unasked.
     *
     * @param  list<array<string, mixed>>  $audit  a plan's `cue_edge_widening`
     * @return list<array{span_index: int, edge: string, original_time: float}>
     */
    public static function unresolvedEdges(array $audit): array
    {
        return array_values(array_map(
            static fn (array $entry): array => ['span_index' => (int) $entry['span_index'], 'edge' => (string) $entry['edge'], 'original_time' => (float) $entry['original_time']],
            array_filter($audit, static fn (array $entry): bool => EdgeReason::of($entry)?->isUnresolved() === true),
        ));
    }

    /**
     * Held sections a final cut reaches into, other than the sections it is cutting. Holds are
     * checked against section bounds before edges widen into words and cues; a widened edge can
     * then carry held content into the output through a cue it shares with the held section.
     *
     * A hold is on content ({@see HoldSectionForContentReview}): what it was found on and what the
     * held section's own output cuts. Within the section's bounds, a stretch outside both is not held
     * content: 1337's song section had grown past its music over the next item's first words (E24
     * gives speech after a song to the next item), and the sermon's start, widened to that first
     * word, was refused for reaching it (11-07). A held section whose own cut cannot be planned, or
     * that is not a section output (a sermon), is judged by its whole span, as before.
     *
     * @param  list<array{start_time: float, end_time: float}>  $segments
     * @param  list<int>  $cutSectionIds
     * @return list<int>
     */
    public function heldSectionsCrossed(MediaProcessingLog|OutputEdgeEvidence $run, array $segments, array $cutSectionIds): array
    {
        $evidence = OutputEdgeEvidence::of($run);

        return array_values($evidence->sections()
            ->filter(fn (ServiceSection $section): bool => ! in_array($section->id, $cutSectionIds, true)
                && HoldSectionForContentReview::isHeld($section->metadata->reviewFlags ?? [])
                && array_any($this->heldContent($section, $evidence), static fn (array $held): bool => array_any($segments,
                    static fn (array $segment): bool => $segment['start_time'] < $held[1] - 0.001 && $segment['end_time'] > $held[0] + 0.001)))
            ->map(static fn (ServiceSection $section): int => $section->id)->all());
    }

    /**
     * The stretches of a held section its hold protects: its own output's cut and its holds' recorded
     * spans, inside the section's bounds; or the whole span when its own cut cannot be planned.
     *
     * @return list<array{0: float, 1: float}>
     */
    private function heldContent(ServiceSection $section, OutputEdgeEvidence $evidence): array
    {
        $bounds = [(float) $section->start_time, (float) $section->end_time];
        if (! in_array($section->section_type, [ServiceSectionType::Song, ServiceSectionType::ShortTalk, ServiceSectionType::BibleReading], true)) {
            return [$bounds];
        }
        try {
            $stretches = array_map(static fn (array $segment): array => [(float) $segment['start_time'], (float) $segment['end_time']], $this->forSection($section, evidence: $evidence)['segments']);
        } catch (Throwable) {
            // Unplannable (missing evidence or an invalid plan): the whole span stays protected.
            return [$bounds];
        }
        foreach ($section->metadata->raw[HoldSectionForContentReview::METADATA_KEY] ?? [] as $hold) {
            if (is_array($hold) && is_numeric($hold['start_time'] ?? null) && is_numeric($hold['end_time'] ?? null)) {
                $stretches[] = [(float) $hold['start_time'], (float) $hold['end_time']];
            }
        }

        return array_values(array_filter(
            array_map(static fn (array $stretch): array => [max($stretch[0], $bounds[0]), min($stretch[1], $bounds[1])], $stretches),
            static fn (array $stretch): bool => $stretch[1] > $stretch[0],
        ));
    }
}
