<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Enums\ServiceSectionType;
use App\Enums\SoundClass;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\WordEdges\WordPlacedEdge;
use App\Services\ChurchService\SectionPublication\SectionPublicationHandlerFactory;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Services\Sermon\SermonExtractionPlanResolver;
use App\Support\MediaProcessingVersion;
use App\Support\OpenAiChatPayload;
use App\Support\OpenAiFlexFallback;
use App\Support\OpenAiUsageLogger;
use OpenAI\Laravel\Facades\OpenAI;

/**
 * Whether a cut between two spoken items splits a sentence or a thought, asked of the structure
 * model and answered before the cut is made.
 *
 * Canary 11's listening (operator, 2026-10-06): a cut must keep each sentence wholly in or wholly
 * out of the output. Whisper's punctuation cannot say where a thought ends ("…let's have our
 * morning reading. | It's quite a short one." is one handover), and "you can tell that the
 * sentences are joined by meaning, so presumably an LLM can". A read-only evaluation on the
 * canary's judged edges agreed on edges between two spoken items. At song edges the words are
 * misheard lyrics ("Let's ‖ pray." is a sung "Bless the Lord"), and the answers moved with the
 * prompt, so song edges are left to the song rule and each edge is asked twice: only a move both
 * answers name is made. The one exception is an opening the dead-feed rule exposes (957's
 * microphone check), which has no spoken neighbour but is still asked about.
 *
 * Asking at a sermon's K16 end beside a song, at a spoken end with no next section and at every
 * opening without a neighbour was measured on 10-19 against the ruled edges, and withdrawn: of
 * 232 edges ruled right it moved 11 and held 24 for review, to fix 4
 * (storage/scratch/edge-gate-20261019, plan §4.0).
 *
 * Answers are banked per cut on the edge step ({@see self::prepare()}) and only read when a plan
 * is made, as edge word timings are: planning runs many times and must not call a model. An edge
 * with no banked answer keeps its word-pause cut.
 */
class SpokenEdgeSentenceCheck
{
    /** Bumped whenever the prompt changes, so answers to an older question are not reused. */
    public const PROMPT_VERSION = 1;

    private const ARTIFACT_PREFIX = 'edge-sentence-';

    /** {@see self::outputEdges()}'s tag on an opening the dead-feed rule exposes. */
    private const DEAD_FEED_OPENING = 'dead_feed_opening';

    /** A section boundary further than this from the edge is not the edge's neighbour. */
    private const NEIGHBOUR_TOLERANCE = 2.0;

    /** Seconds of transcript the model reads on each side of the cut. */
    private const CONTEXT_SECONDS = 20.0;

    private const SYSTEM_PROMPT = <<<'TXT'
You check where a church-service video is cut. You get the transcript around one cut, marked ‖, and which side of the cut is in the video. Rules, from the person who reviews these videos:
- A cut must not split a sentence or a single thought. Each sentence goes wholly into the video or wholly out of it, on the side it belongs to by meaning. Transcript punctuation is automatic and can split one thought into two "sentences" ("Let's have our reading. It's quite a short one." is one handover).
- A cut between two complete thoughts is right, even if the neighbouring words are related.
Answer in JSON: {"decision": "keep" | "extend" | "shrink", "words_to_move": "<the exact words, copied from the transcript, that would cross the cut, or empty>", "reason": "<one sentence>"}. "extend" moves the cut outward so the video takes in the rest of a split thought; "shrink" moves it inward so the video drops the partial thought. Choose "keep" unless the cut splits a thought.
TXT;

    /**
     * Ask about every boundary between two spoken items that is an edge of an output, whose cut
     * has no banked answer. A join inside the sermon's output is cut nowhere (canary 12: 1050's
     * two moves changed nothing), unless a clip extracted on its own starts or ends there
     * ({@see self::outputEdges()}).
     * `unchecked` counts output edges between spoken items with no decoded words: their sentence
     * boundary is not known to be right, only not asked.
     *
     * @param  list<int>  $sermonSectionIds  The sermon output's sections, as composed for this run
     * @param  array{reading_section_id: int, start_time: float, end_time: float}|null  $introduction  The composition's introduction
     * @return array{edges: int, asked: int, agreed_moves: int, unchecked: int}
     */
    public function prepare(MediaProcessingLog $log, array $sermonSectionIds = [], ?array $introduction = null): array
    {
        $placement = app(WordPlacedEdge::class);
        $evidence = app(OutputEdgeWordTimings::class);
        $cues = $evidence->cues($log);
        $summary = ['edges' => 0, 'asked' => 0, 'agreed_moves' => 0, 'unchecked' => 0];
        $edges = [];
        $sections = $log->serviceSections()->orderBy('start_time')->get();

        foreach ($sections as $section) {
            $edges[sprintf('start@%.3f', (float) $section->start_time)] = ['start', (float) $section->start_time];
            $edges[sprintf('end@%.3f', (float) $section->end_time)] = ['end', (float) $section->end_time];
        }

        $exposed = $this->outputEdges($log, array_values($sections->all()), $sermonSectionIds, $introduction);
        foreach ($exposed as [$edge, $time]) {
            $edges[sprintf('%s@%.3f', $edge, $time)] = [$edge, $time];
        }

        foreach ($edges as [$edge, $original]) {
            $deadFeedOpening = array_any($exposed, static fn (array $cut): bool => ($cut[2] ?? null) === self::DEAD_FEED_OPENING && abs($cut[1] - $original) < 0.001);
            if (! $this->canCheck($log, $original, $edge, $deadFeedOpening)
                || ! array_any($exposed, static fn (array $cut): bool => $cut[0] === $edge && abs($cut[1] - $original) < 0.001)) {
                continue;
            }

            $placed = $placement->read($log, $cues, $original, $edge);

            if ($placed === null) {
                $summary['unchecked']++;

                continue;
            }

            $summary['edges']++;
            $wide = app(OutputEdgeWordTimings::class)->window($cues, $original, $log->duration, $log);
            if ($wide !== null && isset($wide['window_rule'])) {
                $placed['words'] = app(OutputEdgeWordTimings::class)->read($log, $wide)['words'];
                $placed['window'] = $wide;
            }
            $prompt = $this->prompt(OutputEdgeEvidence::of($log), $cues, $placed['words'], $placed['window'], $placed['time'], $edge, $deadFeedOpening);
            $identity = $this->identity($log, $placed['window'], $original, $edge, $placed['time'], $prompt, $deadFeedOpening);

            if ($this->read($log, $identity) !== null) {
                continue;
            }

            $calls = [$this->ask($log, $prompt, $deadFeedOpening), $this->ask($log, $prompt, $deadFeedOpening)];
            $record = ['identity' => $identity, 'prompt' => $prompt, 'calls' => $calls, ...$this->agreement($calls)];
            app(ServiceArtifactStorage::class)->putJson($log->processing_id, $this->kind($identity), $record);
            $log->refresh();
            $summary['asked']++;
            $summary['agreed_moves'] += $record['agreed'] && $record['decision'] !== 'keep' ? 1 : 0;
        }

        return $summary;
    }

    /**
     * The times an output is cut at: both edges of each section cut as a clip of its own (one with
     * a publication handler: songs, short talks; a talk cut with its reading opens at the
     * reading's start, {@see TalkReadingPairing}), and the edges of the sermon output's parts that
     * extraction cuts. Parts join only where the planned spans touch or overlap, as extraction
     * merges them ({@see CueSafeExtractionPlan::forSpans()}): a second's gap the plan keeps is
     * two cuts (Codex review, 2026-10-07). Without the edge words to plan, every part's edges are
     * taken as cut. Each cut is an output's start or end: a clip ending where the sermon output
     * runs on is no cut at the sermon part's start. An opening the dead-feed rule moves the sermon
     * or a talk to is a cut too, tagged so it can be asked about without a spoken neighbour.
     *
     * @param  list<ServiceSection>  $sections
     * @param  list<int>  $sermonSectionIds
     * @param  array{reading_section_id: int, start_time: float, end_time: float}|null  $introduction  The composition's, which opens the output's first part
     * @return list<array{0: 'start'|'end', 1: float, 2?: 'dead_feed_opening'}>
     */
    public function outputEdges(MediaProcessingLog $log, array $sections, array $sermonSectionIds, ?array $introduction = null): array
    {
        $handlers = app(SectionPublicationHandlerFactory::class);
        $pairing = app(TalkReadingPairing::class);
        $evidence = OutputEdgeEvidence::of($log);
        $edges = [];
        $selected = [];

        foreach ($sections as $section) {
            $end = (float) $section->end_time;

            if ($handlers->forSection($section) !== null) {
                // A talk cut with its reading opens at the reading, and plays on through the join.
                $cut = $pairing->sectionsCut($section);
                array_push($edges, ['start', (float) $cut[0]->start_time], ['end', $end]);

                if ($section->section_type === ServiceSectionType::ShortTalk) {
                    try {
                        array_push($edges, ...self::deadFeedOpenings(app(CueSafeExtractionPlan::class)->forSection($section, evidence: $evidence)));
                    } catch (OutputEdgeTimingsMissing) {
                        // Without its words the talk is not cut, so it has no opening to ask about.
                    }
                }
            }

            if (in_array($section->id, $sermonSectionIds, true)) {
                $selected[] = $section;
            }
        }

        if ($selected === []) {
            return $edges;
        }

        $parts = app(SermonExtractionPlanResolver::class)->plannedParts($log, $selected, $introduction);

        try {
            $planned = app(CueSafeExtractionPlan::class)->forSpans($log, $parts, sermonEnd: true);
            $segments = $planned['segments'];
            array_push($edges, ...self::deadFeedOpenings($planned));
        } catch (OutputEdgeTimingsMissing) {
            $segments = $parts;
        }

        // Each part is cut within the planned segment holding its middle.
        $segmentOf = static fn (array $part): ?int => array_key_first(array_filter($segments, static fn (array $segment): bool => $segment['start_time'] <= ($part['start_time'] + $part['end_time']) / 2
            && $segment['end_time'] >= ($part['start_time'] + $part['end_time']) / 2));

        // Segments that meet play straight through: each keeps its own sound, but nothing is cut
        // between them.
        $together = static function (?int $a, ?int $b) use ($segments): bool {
            if ($a === null || $b === null) {
                return false;
            }
            [$first, $second] = [min($a, $b), max($a, $b)];
            for ($index = $first; $index < $second; $index++) {
                if (abs($segments[$index]['end_time'] - $segments[$index + 1]['start_time']) > 0.001) {
                    return false;
                }
            }

            return true;
        };

        foreach ($parts as $index => $part) {
            $previous = $parts[$index - 1] ?? null;
            $next = $parts[$index + 1] ?? null;

            if ($previous === null || ! $together($segmentOf($previous), $segmentOf($part))) {
                $edges[] = ['start', $part['start_time']];
            }

            if ($next === null || ! $together($segmentOf($next), $segmentOf($part))) {
                $edges[] = ['end', $part['end_time']];
            }
        }

        return $edges;
    }

    /**
     * The openings the dead-feed rule moved a spoken output to.
     *
     * @param  array{cue_edge_widening: list<array<string, mixed>>, ...<string, mixed>}  $plan
     * @return list<array{0: 'start', 1: float, 2: 'dead_feed_opening'}>
     */
    private static function deadFeedOpenings(array $plan): array
    {
        return array_values(array_map(static fn (array $entry): array => ['start', (float) $entry['dead_feed']['time'], self::DEAD_FEED_OPENING],
            array_filter($plan['cue_edge_widening'], static fn (array $entry): bool => $entry['edge'] === 'start' && isset($entry['dead_feed']['time']))));
    }

    /**
     * The sections either side of a boundary, when both are spoken; null at a song or the
     * recording's ends.
     *
     * @return array{before: ServiceSection, after: ServiceSection}|null
     */
    public function spokenSides(MediaProcessingLog|OutputEdgeEvidence $run, float $time): ?array
    {
        $evidence = OutputEdgeEvidence::of($run);
        $before = null;
        $after = null;

        foreach ($evidence->sections() as $section) {
            $start = (float) $section->start_time;
            $end = (float) $section->end_time;

            if ($end <= $time + self::NEIGHBOUR_TOLERANCE && $end >= $time - self::NEIGHBOUR_TOLERANCE && $start < $time) {
                $before = $section;
            }

            if ($start >= $time - self::NEIGHBOUR_TOLERANCE && $start <= $time + self::NEIGHBOUR_TOLERANCE && $end > $time && $after === null) {
                $after = $section;
            }
        }

        if ($before === null || $after === null || $before->is($after)
            || $before->section_type === ServiceSectionType::Song || $after->section_type === ServiceSectionType::Song) {
            return null;
        }

        return ['before' => $before, 'after' => $after];
    }

    /**
     * An edge between two spoken items, or an opening the dead-feed rule exposes in the speech of
     * a sermon, reading or short talk (957), which has no spoken neighbour to be between.
     */
    public function canCheck(MediaProcessingLog|OutputEdgeEvidence $run, float $time, string $edge, bool $deadFeedOpening = false): bool
    {
        $evidence = OutputEdgeEvidence::of($run);
        if ($this->spokenSides($evidence, $time) !== null) {
            return true;
        }
        if (! $deadFeedOpening || $edge !== 'start') {
            return false;
        }
        $timeline = $evidence->timeline();
        $window = $timeline?->windowAt($time);

        return $window !== null && $timeline->classOf($window) === SoundClass::Speech
            && $evidence->sections()->contains(static fn (ServiceSection $section): bool => in_array($section->section_type, [ServiceSectionType::Sermon, ServiceSectionType::BibleReading, ServiceSectionType::ShortTalk], true)
                && (float) $section->start_time <= $time + self::NEIGHBOUR_TOLERANCE && (float) $section->end_time > $time);
    }

    /**
     * What a banked answer was given on: the cut, the model and both prompts, and the transcript the
     * model read. A line re-transcribed at the same times is a new question (Codex review,
     * 2026-10-07): the answer judged other words. So is any change to the instructions.
     *
     * @param  array{start: float, end: float}  $window
     * @return array<string, mixed>
     */
    public function identity(MediaProcessingLog|OutputEdgeEvidence $run, array $window, float $original, string $edge, float $cut, string $prompt, bool $deadFeedOpening = false): array
    {
        $evidence = OutputEdgeEvidence::of($run);

        return [
            'processing_id' => $evidence->processingId,
            'window' => [round($window['start'], 3), round($window['end'], 3)],
            'original' => round($original, 3),
            'edge' => $edge,
            'cut' => round($cut, 3),
            'model' => (string) config('media-processing.service_structure.model'),
            'prompt_version' => self::PROMPT_VERSION,
            'transcript' => hash('sha256', $prompt),
            'system_prompt' => hash('sha256', self::systemPrompt($deadFeedOpening)),
            'media_processing' => MediaProcessingVersion::signature(),
        ];
    }

    /**
     * The identity of the answer the planner may read for a word-pause cut: as
     * {@see self::prepare()} banked it, from the same transcript.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float}  $window
     * @return array<string, mixed>
     */
    public function identityFor(MediaProcessingLog|OutputEdgeEvidence $run, array $cues, array $words, array $window, float $original, string $edge, float $cut, bool $deadFeedOpening = false): array
    {
        $evidence = OutputEdgeEvidence::of($run);

        return $this->identity($evidence, $window, $original, $edge, $cut, $this->prompt($evidence, $cues, $words, $window, $cut, $edge, $deadFeedOpening), $deadFeedOpening);
    }

    /**
     * The banked answer for this cut, or null when it was never asked.
     *
     * @param  array<string, mixed>  $identity
     * @return array{agreed: bool, decision: string|null, words_to_move: string|null}|null
     */
    public function read(MediaProcessingLog|OutputEdgeEvidence $run, array $identity): ?array
    {
        $evidence = OutputEdgeEvidence::of($run);
        foreach ($evidence->banked($this->kind($identity)) as $payload) {
            if (($payload['identity'] ?? null) == $identity && is_bool($payload['agreed'] ?? null)) {
                return ['agreed' => $payload['agreed'], 'decision' => $payload['decision'] ?? null, 'words_to_move' => $payload['words_to_move'] ?? null];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $identity */
    private function kind(array $identity): string
    {
        return self::ARTIFACT_PREFIX.hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * The transcript around the cut as the model reads it: whole lines, with the decoded words
     * splitting the line the cut falls in.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float}  $window
     */
    private function prompt(OutputEdgeEvidence $evidence, array $cues, array $words, array $window, float $cut, string $edge, bool $deadFeedOpening = false): string
    {
        $before = [];
        $after = [];

        foreach (DecodedWords::tokens($cues, $words, $window, $cut - self::CONTEXT_SECONDS, $cut + self::CONTEXT_SECONDS) as $token) {
            if (($token['start'] + $token['end']) / 2 < $cut) {
                $before[] = $token['word'];
            } else {
                $after[] = $token['word'];
            }
        }

        $sides = $this->spokenSides($evidence, $cut) ?? $this->spokenSides($evidence, $edge === 'start' ? $cut + 0.1 : $cut - 0.1);
        $video = $edge === 'start' ? ($sides['after'] ?? null) : ($sides['before'] ?? null);
        $neighbour = $edge === 'start' ? ($sides['before'] ?? null) : ($sides['after'] ?? null);

        $opening = $deadFeedOpening && $sides === null
            ? "This is the opening of a sermon, reading or short talk. A microphone check or leftover material from the previous item is not its opening; remove that material as a whole. The recording may join its first sentence partway through: those words are still its own, so keep them. Keep the introduction (including 'Let me begin'), the reading's announcement and any opening prayer. Never skip introductory content just to reach the main argument.\n"
            : '';

        return $opening.sprintf(
            "The video is the %s. Next to it is the %s.\nThe cut is where the video %s; the video is the text %s ‖.\n\nTranscript:\n%s ‖ %s",
            $video !== null ? str_replace('_', ' ', $video->section_type->value) : 'item',
            $neighbour !== null ? str_replace('_', ' ', $neighbour->section_type->value) : 'item',
            $edge === 'start' ? 'starts' : 'ends',
            $edge === 'start' ? 'after' : 'before',
            implode(' ', $before),
            implode(' ', $after),
        );
    }

    /**
     * The rules the model is given; an exposed opening may also drop a whole microphone check, but
     * never the first sentence the feed came back during (1269 lost "…of a little boy who went to
     * church with his mother" as a fragment; operator, 2026-10-22).
     */
    private static function systemPrompt(bool $deadFeedOpening): string
    {
        return self::SYSTEM_PROMPT.($deadFeedOpening
            ? "\nAn opening check also removes complete microphone checks or material belonging to the previous item: choose shrink for that material even when it forms a whole thought. Keep the item's own introduction, reading announcement and opening prayer. A first sentence the recording joins partway through is the item's own words, not a split thought: keep it."
            : '');
    }

    /** @return array{decision: string|null, words_to_move: string|null, reason: string|null} */
    private function ask(MediaProcessingLog $log, string $prompt, bool $deadFeedOpening = false): array
    {
        $model = (string) config('media-processing.service_structure.model');

        $result = OpenAiFlexFallback::send(OpenAiChatPayload::forModel([
            'model' => $model,
            'messages' => [['role' => 'system', 'content' => self::systemPrompt($deadFeedOpening)], ['role' => 'user', 'content' => $prompt]],
            'response_format' => ['type' => 'json_object'],
            'max_completion_tokens' => 4000, 'service_tier' => config('openai.service_tier'),
        ], reasoningEffort: 'medium'), static fn (array $payload) => OpenAI::chat()->create($payload), 'edge_sentence_check');
        $response = $result->response;
        OpenAiUsageLogger::log($response, 'edge_sentence_check', $model, $log->processing_id, 'medium', serviceTier: $result->serviceTier);
        $answer = json_decode($response->choices[0]->message->content ?? 'null', true);

        $decision = is_array($answer) && in_array($answer['decision'] ?? null, ['keep', 'extend', 'shrink'], true) ? $answer['decision'] : null;

        return [
            'decision' => $decision,
            'words_to_move' => is_array($answer) && is_string($answer['words_to_move'] ?? null) ? $answer['words_to_move'] : null,
            'reason' => is_array($answer) && is_string($answer['reason'] ?? null) ? $answer['reason'] : null,
        ];
    }

    /**
     * @param  list<array{decision: string|null, words_to_move: string|null, reason: string|null}>  $calls
     * @return array{agreed: bool, decision: string|null, words_to_move: string|null}
     */
    private function agreement(array $calls): array
    {
        $normalize = static fn (?string $text): string => trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower((string) $text)));
        [$first, $second] = $calls;
        $agreed = $first['decision'] !== null && $first['decision'] === $second['decision']
            && ($first['decision'] === 'keep' || $normalize($first['words_to_move']) === $normalize($second['words_to_move']));

        return ['agreed' => $agreed, 'decision' => $agreed ? $first['decision'] : null, 'words_to_move' => $agreed ? $first['words_to_move'] : null];
    }
}
