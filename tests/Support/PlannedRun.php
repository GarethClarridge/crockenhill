<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Actions\FlagSermonRunsIntoRecordingEnd;
use App\Actions\HoldSectionForContentReview;
use App\Actions\TrimPlannedSermon;
use App\Enums\ServiceSectionType;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Models\ChurchServiceSourceRecord;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\OutputEdgeAnswers;
use App\Services\ChurchService\OutputEdges\EvidenceNeeds;
use App\Services\ChurchService\OutputEdges\EvidenceStage;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\PrepareOutputEdgeEvidence;
use App\Services\ChurchService\PublicationPlanValidator;
use App\Services\ChurchService\Structure\EnsembleReviewGate;
use App\Services\ChurchService\TalkReadingPairing;
use App\Services\Processing\RequiredMediaOutputs;
use App\Services\Sermon\SermonExtractionPlanResolver;
use Closure;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Everything the cutting rules decide about one recording as the code stands, for {@see PlannedRunComparison} to set
 * beside the same recording under other code (#1546). It asks the services the pipeline asks and replaces none of them.
 *
 * Every output has one outcome, so that a cut that is missing always says why:
 *  - `ready`: the plan can be cut;
 *  - `held`: there is a plan, and a question stops it;
 *  - `missing_evidence`: words the plan needs were never decoded;
 *  - `empty`: no section to cut, with the composition's own reason;
 *  - `invalid`: the plan was refused as impossible.
 *
 * `waiting` is the section's own review state, which the cutting rules do not decide. `final` is what a listener would
 * hear, after the trims made at extraction, and a sermon's `ending` is how extraction judges the recording's end. `unread` is evidence the plan looked for and did not find, whether or not the
 * rule that wanted it said so (#1523, #1524).
 *
 * Any other error is thrown: a run that could not be read is not a run with nothing to cut.
 */
final class PlannedRun
{
    private const array SECTION_OUTPUTS = [ServiceSectionType::Song, ServiceSectionType::ShortTalk, ServiceSectionType::BibleReading];

    /** @return array<string, mixed> */
    public static function record(MediaProcessingLog $run): array
    {
        $evidence = new OutputEdgeEvidence($run);
        $sections = $evidence->sections();
        $outputs = [];

        foreach ($sections->filter(static fn (ServiceSection $section): bool => in_array($section->section_type, self::SECTION_OUTPUTS, true)) as $section) {
            $outputs['section:'.$section->id] = self::section($run, $section, $evidence);
        }

        $outputs['sermon'] = self::sermon($run, $evidence);

        return RuledEndingPlanSnapshots::normalise([
            'run' => $run->id,
            'service' => [$run->extracted_date?->format('Y-m-d'), $run->extracted_service],
            'historic' => $run->historic_import_operation_id !== null,
            'source_sha256' => $run->stagedSourceFileHash(),
            'rows_sha256' => self::rows($run, $sections->all()),
            'sections' => $sections->map(static fn (ServiceSection $section): array => ['id' => $section->id, 'type' => $section->section_type->value,
                'start_time' => (float) $section->start_time, 'end_time' => (float) $section->end_time])->all(),
            'operator_edges' => (object) array_filter($sections->mapWithKeys(static fn (ServiceSection $section): array => [
                $section->id => array_map(static fn (array $answer): float => (float) $answer['time'], OutputEdgeAnswers::recordsOf($section))])->all()),
            'would_gather' => self::listed(app(PrepareOutputEdgeEvidence::class)->outstanding($run)),
            'outputs' => $outputs,
        ]);
    }

    /** @return array<string, mixed> */
    private static function section(MediaProcessingLog $run, ServiceSection $section, OutputEdgeEvidence $evidence): array
    {
        $planner = app(CueSafeExtractionPlan::class);
        $cut = app(TalkReadingPairing::class)->sectionsCut($section, $evidence->sections(...));
        $output = [
            'type' => $section->section_type->value,
            'cut_from' => array_map(static fn (ServiceSection $part): int => $part->id, $cut),
            'waiting' => $section->needs_manual_review || array_any($cut, static fn (ServiceSection $part): bool => HoldSectionForContentReview::isHeld($part->metadata->reviewFlags ?? [])),
            'unread' => self::unread($run, $evidence, static fn (OutputEdgeEvidence $asking): array => $planner->forSection($section, evidence: $asking)),
        ];

        try {
            $plan = $planner->forSection($section, evidence: $evidence);
        } catch (OutputEdgeTimingsMissing $missing) {
            return [...$output, ...self::missing($missing->getMessage(), $missing->window)];
        }

        $output += ['plan' => $plan, 'answer_keys' => self::answerKeys($plan['cue_edge_widening']),
            // A song or talk is cut once, its MP3 with its picture.
            'final' => ['segments' => $plan['segments'], 'audio_segments' => null]];

        try {
            $violations = app(PublicationPlanValidator::class)->validate($run, $cut, $plan['segments'], $plan['cue_edge_widening'], $plan['unresolved_intervals'] ?? []);
        } catch (InvalidArgumentException $refused) {
            return [...$output, 'outcome' => 'invalid', 'reason' => $refused->getMessage()];
        }

        return [...$output, 'outcome' => $violations === [] ? 'ready' : 'held', 'reason' => self::reasons(array_column($violations, 'kind'))];
    }

    /** @return array<string, mixed> */
    private static function sermon(MediaProcessingLog $run, OutputEdgeEvidence $evidence): array
    {
        $output = ['type' => 'sermon', 'cut_from' => [], 'waiting' => false];

        try {
            $plan = app(SermonExtractionPlanResolver::class)->resolve($run);
        } catch (InvalidArgumentException $refused) {
            return [...$output, 'outcome' => 'invalid', 'reason' => $refused->getMessage()];
        }

        $metadata = $plan['metadata'];
        $output['cut_from'] = $metadata['selected_section_ids'];
        $selected = array_values($evidence->sections()->filter(static fn (ServiceSection $section): bool => in_array($section->id, $output['cut_from'], true))->all());
        $output['unread'] = $selected === [] ? [] : self::unread($run, $evidence, static fn (OutputEdgeEvidence $asking): array => app(CueSafeExtractionPlan::class)
            ->forSpans($asking, app(SermonExtractionPlanResolver::class)->plannedParts($run, $selected, $metadata['introduction'] ?? null), sermonEnd: true));
        $risks = array_column($metadata['risks'] ?? [], 'kind');

        if (($metadata['reason'] ?? null) === 'edge_word_timings_missing') {
            return [...$output, ...self::missing($metadata['edge_word_timings_error'], $metadata['edge_word_timings_window']), 'also_held' => self::reasons($risks)];
        }

        if ($plan['segments'] === []) {
            return [...$output, 'outcome' => 'empty', 'reason' => $evidence->sections()->contains('section_type', ServiceSectionType::Sermon)
                ? self::reasons($risks) : 'no_sermon_section'];
        }

        $held = [...$risks, ...array_column($metadata['plan_violations'] ?? [], 'kind'),
            ...(($metadata['held_sermon_section_ids'] ?? []) === [] ? [] : ['content_held']),
            ...(($metadata['review_state_blocked_sections'] ?? []) === [] ? [] : ['section_awaiting_review']),
            ...(app(EnsembleReviewGate::class)->requiresReview($run, $plan['segments']) ? ['structure_answers_not_applied'] : [])];
        $output += ['plan' => $plan, 'answer_keys' => self::answerKeys($metadata['cue_edge_widening'])];

        // Extraction asks for a review, or marks the sermon part of a recording, on this alone; the cut need not move.
        $output['ending'] = app(FlagSermonRunsIntoRecordingEnd::class)->assess($run, $plan['segments']);

        try {
            // On a copy: the trims record what they measured, and nothing here may be kept.
            $output['final'] = app(TrimPlannedSermon::class)($run->fresh() ?? $run, $plan['segments'], $plan['audio_segments'] ?? null, app(RequiredMediaOutputs::class)->requiresMainVideo($run), $metadata['unresolved_intervals'] ?? []);
        } catch (InvalidArgumentException $refused) {
            return [...$output, 'outcome' => 'invalid', 'reason' => $refused->getMessage()];
        }

        return [...$output, 'outcome' => ($metadata['requires_review'] ?? true) || $held !== [] ? 'held' : 'ready', 'reason' => self::reasons($held)];
    }

    /**
     * @param  array<string, mixed>|null  $window
     * @return array{outcome: string, reason: string, window: array<string, mixed>|null}
     */
    private static function missing(string $message, ?array $window): array
    {
        return ['outcome' => 'missing_evidence', 'reason' => $message, 'window' => $window];
    }

    /** @param  list<string>  $kinds */
    private static function reasons(array $kinds): ?string
    {
        $kinds = array_unique($kinds);
        sort($kinds);

        return $kinds === [] ? null : implode(' + ', $kinds);
    }

    /**
     * The identities an operator's answers to these edges are matched on; one that changes orphans its answer.
     *
     * @param  list<array<string, mixed>>  $audit
     * @return list<string>
     */
    private static function answerKeys(array $audit): array
    {
        return array_values(array_map(CueSafeExtractionPlan::edgeAnswerKey(...), array_filter($audit, static fn (array $entry): bool => isset($entry['output'], $entry['evidence']))));
    }

    /**
     * Planned a second time, only to hear what it asks for: asking can raise where a finished plan would carry on.
     *
     * @param  Closure(OutputEdgeEvidence): array<string, mixed>  $plan
     * @return list<array<string, mixed>>
     */
    private static function unread(MediaProcessingLog $run, OutputEdgeEvidence $evidence, Closure $plan): array
    {
        $needs = new EvidenceNeeds;
        $asking = new OutputEdgeEvidence($run, sections: array_values($evidence->sections()->all()), needs: $needs);

        // The large readings, which nothing is asked for by. Only time is lost if one of these names goes out of date.
        foreach (['levels' => $evidence->levels(...), 'timeline' => $evidence->timeline(...), 'cues' => $evidence->recordedCues(...), 'windows' => $evidence->decodedWindows(...),
            'heard 0' => $evidence->heardWords(...), 'heard 1' => static fn (): array => $evidence->heardWords(spokenOnly: true),
            'dead feed' => $evidence->deadFeed(...), 'dead feed identity' => $evidence->deadFeedInputIdentity(...)] as $name => $read) {
            $asking->once($name, static fn (): mixed => $read());
        }

        try {
            $plan($asking);
        } catch (OutputEdgeTimingsMissing) {
            // Noted, which is all that was wanted.
        }

        return self::listed($needs);
    }

    /** @return list<array<string, mixed>> */
    private static function listed(EvidenceNeeds $needs): array
    {
        $listed = [];

        foreach (EvidenceStage::cases() as $stage) {
            $windows = $needs->windowsAt($stage);

            foreach ($needs->of($stage) as $key => $what) {
                $listed[] = ['stage' => $stage->value, 'key' => $key, ...array_diff_key($windows[$key] ?? $what, ['cues' => true])];
            }
        }

        return $listed;
    }

    /**
     * The rows a plan can be made from. Artifacts are hashed as they are read ({@see FrozenEdgeReads}).
     *
     * @param  list<ServiceSection>|array<int, ServiceSection>  $sections
     */
    private static function rows(MediaProcessingLog $run, array $sections): string
    {
        $service = $run->churchService;
        $items = $service?->items()->orderBy('id')->get()->all() ?? [];
        $records = $service === null ? [] : ChurchServiceSourceRecord::query()->with('assertions')->where('church_service_id', $service->id)->orderBy('id')->get()->all();
        $songs = array_unique(array_filter([...array_map(static fn (ServiceSection $section): ?int => $section->resolvedSongId(), $sections), ...array_column($items, 'song_id')]));
        $read = static fn (Model $row): array => $row->getAttributes();

        return hash('sha256', serialize([
            $run->getAttributes(), array_map($read, $sections), $service?->getAttributes(), array_map($read, $items),
            array_map(static fn (ChurchServiceSourceRecord $record): array => [$read($record), ...$record->assertions->sortBy('id')->map($read)->values()->all()], $records),
            Song::query()->whereKey($songs)->orderBy('id')->get()->map($read)->all(),
        ]));
    }
}
