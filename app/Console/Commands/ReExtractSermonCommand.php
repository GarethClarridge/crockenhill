<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\HoldSectionForContentReview;
use App\Actions\ServiceReview\AnswerServiceStructureEnsembleQuestion;
use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\ServiceSectionSyncService;
use App\Services\HistoricMedia\HistoricStagingContextRegistry;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Services\Sermon\SermonExtractionPlanResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

/**
 * Re-cut a finished run's sermon from the structure it already has.
 *
 * Confirming or correcting a service's structure moves where the sermon starts
 * and ends, so the published audio has to be rebuilt. Re-running the whole
 * pipeline would re-transcribe and re-detect to get there — expensive, and the
 * detector is not deterministic across passes, so it can answer differently and
 * undo the correction being published. This resumes at the extraction phase
 * instead, keeping the sections, transcript and RMS log exactly as they are.
 *
 * A plan that falls back to the run's recorded bounds is refused, dry run
 * included: it is not a cut from the structure, and the extraction job judges
 * such a plan against the RMS blocks and may refuse it after this command has
 * reported success. A content-held sermon is the common cause; naming it with
 * `--held-section` re-cuts its span and leaves the hold in place.
 *
 * `--apply-answers` is for a run whose ensemble answers were recorded after its media was cut: the
 * page leaves such a run's sections alone, because rewriting them could delete clips. The option
 * previews the structure the answers decide, refuses when a non-sermon section holding media would
 * lose it, and otherwise writes the sections and carries on to the re-cut.
 *
 * Edge words not yet decoded on current code (every run after a media-version bump) are no
 * reason to refuse: the chain resumes at TranscribeOutputEdges, which decodes them, so the
 * command checks the structure alone and ExtractSermon checks the finished plan.
 */
class ReExtractSermonCommand extends Command
{
    protected $signature = 'sermons:re-extract
                            {processing_id : The processing ID of the run to re-cut}
                            {--held-section= : A content-held sermon section of this run whose span is right to re-cut; its hold stays}
                            {--apply-answers : First write the sections that the recorded ensemble answers decide (replayed from the banked draws, no new model calls); refused if that would delete cut media of a non-sermon section}
                            {--dry-run : Report the span change without dispatching}
                            {--yes : Skip the confirmation prompt (for non-interactive use)}';

    protected $description = "Re-cut a finished run's sermon from its existing service structure";

    public function handle(
        SermonExtractionPlanResolver $planResolver,
        ProcessingRunOrchestrator $orchestrator,
        HistoricStagingContextRegistry $stagingContextRegistry,
    ): int {
        $processingId = (string) $this->argument('processing_id');

        $processingLog = MediaProcessingLog::query()
            ->where('processing_id', $processingId)
            ->first();

        if (! $processingLog instanceof MediaProcessingLog) {
            $this->error("No processing run found for {$processingId}.");

            return self::FAILURE;
        }

        if ($processingLog->serviceSections()->count() === 0) {
            $this->error('This run has no service sections, so there is no structure to re-cut from.');

            return self::FAILURE;
        }

        $heldSection = null;
        $heldSectionOption = $this->option('held-section');

        if ($heldSectionOption !== null) {
            $heldSection = $this->heldSermonOf($processingLog, (int) $heldSectionOption);

            if (! $heldSection instanceof ServiceSection) {
                $this->error("--held-section must name a content-held sermon section of this run; {$heldSectionOption} is not one.");

                return self::FAILURE;
            }
        }

        $stagingContext = $processingLog->historicStagingContext();
        $inspect = fn (callable $callback): mixed => $stagingContext === null
            ? $callback()
            : $stagingContextRegistry->within($stagingContext, \Closure::fromCallable($callback));

        // Checked before anything is written: answers applied to a run that cannot then be re-cut
        // leave rewritten sections and no new media (1164, 12-10).
        $sourcePath = (string) $processingLog->source_file_path;
        $sourceExists = $sourcePath !== '' && (bool) $inspect(
            fn (): bool => Storage::disk((string) config('media-processing.storage.temp_disk'))->exists($sourcePath)
        );

        if (! $sourceExists) {
            // CleanupTemporaryFiles deletes source_file_path when a run completes,
            // so a finished run usually has nothing left to cut from. The media has
            // to be restaged before this can run — for a historic import that is
            // `historic-import:restage-source`.
            //
            // It is deliberately NOT `sermons:import-historic-videos --force`: the
            // batch command rejects `--force` on a definitive manifest run by design,
            // and the importer's resume-completed short-circuit runs before the force
            // check anyway, so that route reports success while doing nothing.
            $this->error("The source media for this run is gone ({$sourcePath}), so it cannot be re-cut. Nothing was changed.");
            $this->line('Restage it first with `historic-import:restage-source`, which accepts a candidate only when it matches the hash the run recorded.');

            return self::FAILURE;
        }

        $answersApplied = false;
        /** @var list<array{id: int|null, section_type: string, start_time: float, end_time: float, change: string}> $answerChanges */
        $answerChanges = [];

        if ($this->option('apply-answers')) {
            $outcome = $this->applyRecordedAnswers($processingLog, $inspect, $answerChanges);

            if ($outcome !== null) {
                return $outcome;
            }

            $answersApplied = ! $this->option('dry-run');
        }

        // A dry run resolves the plan from the sections as they stand: resolving it from the
        // answered ones would mean writing them, and a rolled-back sync still deletes clip files.
        $planProvisional = $this->option('dry-run') && $answerChanges !== [];
        $stopAfterWrite = fn (): int => $this->stopWithAnswersWritten($answersApplied);

        $heldSpanAuthority = $heldSection instanceof ServiceSection
            ? MediaProcessingLog::heldSermonSpanAuthorityFor($heldSection)
            : null;

        /** @var array{mode: string, source: string, segments: array<int, array{start_time: float, end_time: float}>, metadata: array<string, mixed>} $plan */
        $plan = $inspect(fn (): array => $planResolver->resolve($processingLog, $heldSpanAuthority));
        $segments = $plan['segments'];
        $edgeWordsUndecoded = ($plan['metadata']['reason'] ?? null) === 'edge_word_timings_missing';

        if ($edgeWordsUndecoded) {
            if (($plan['metadata']['structure_requires_review'] ?? true) === true) {
                $reason = (string) ($plan['metadata']['structure_reason'] ?? 'sermon_composition_review');

                if ($planProvisional) {
                    return $this->provisionalStop("The current sections' structure requires review ({$reason}).");
                }

                $this->error("The selected structure requires review ({$reason}); resolve it before re-cutting.");
                $this->suggestHeldSermons($processingLog);

                return $stopAfterWrite();
            }

            /** @var list<array{start_time: float, end_time: float}> $segments */
            $segments = $plan['metadata']['structure_segments'] ?? [];
        }

        if ($segments === []) {
            if ($planProvisional) {
                return $this->provisionalStop('The current sections resolve no segments.');
            }

            $this->error('The extraction plan resolved no segments; nothing would be published.');

            return $stopAfterWrite();
        }

        $this->line(sprintf('Run:      %s (%s)', $processingId, $processingLog->status->value));
        $this->line('Recorded: '.$this->recordedCut($processingLog));
        $this->line(sprintf('Planned:  %s  [%s from %s]', $this->spans($segments), (string) ($plan['metadata']['strategy'] ?? 'unknown'), $plan['source']));
        $this->line('Sections: '.$this->plannedSections($processingLog, $plan['metadata']['selected_section_ids'] ?? []));

        if ($planProvisional) {
            $this->reportPlanAgainstAnswers($answerChanges, $plan['metadata']['selected_section_ids'] ?? []);
        }

        if ($edgeWordsUndecoded) {
            $this->line('Edges:    from the structure; the edge words are decoded at TranscribeOutputEdges and ExtractSermon checks the final plan.');
        } elseif (($plan['metadata']['requires_review'] ?? true) === true) {
            $reason = (string) ($plan['metadata']['reason'] ?? 'sermon_composition_review');

            if ($planProvisional) {
                return $this->provisionalStop("This plan from the current sections requires review ({$reason}).");
            }

            $this->error("The selected structure requires review ({$reason}); resolve it before re-cutting.");
            $this->suggestHeldSermons($processingLog);

            return $stopAfterWrite();
        }

        if ($heldSection instanceof ServiceSection && ($plan['metadata']['sermon_section_id'] ?? null) !== $heldSection->id) {
            $this->error("The plan does not cut from the named held section {$heldSection->id}.");

            return $stopAfterWrite();
        }

        if ($heldSection instanceof ServiceSection) {
            $this->line("Held:     section {$heldSection->id} stays held; this re-cut is authorised for its current span only.");
        }

        if ($this->option('dry-run')) {
            $this->info($this->option('apply-answers')
                ? 'Dry run: the answers were not written and nothing was dispatched.'
                : 'Dry run: nothing dispatched.');

            return self::SUCCESS;
        }

        if (! $answersApplied && ! $this->option('yes') && ! $this->confirm('Re-cut and republish this sermon?', false)) {
            $this->line('Aborted.');

            return self::SUCCESS;
        }

        if ($heldSection instanceof ServiceSection) {
            $processingLog->authoriseHeldSermonSpan($heldSection);
        }

        $result = $orchestrator->reExtract($processingLog);

        if (! $result->success) {
            $this->error($result->message);

            return $stopAfterWrite();
        }

        $this->info("Re-extraction dispatched for {$processingId}.");

        return self::SUCCESS;
    }

    /**
     * Previews and, unless this is a dry run, applies the run's recorded ensemble answers.
     *
     * @param  callable(callable): mixed  $inspect
     * @param  list<array{id: int|null, section_type: string, start_time: float, end_time: float, change: string}>  $changes  set to the sections the answers would replace or add
     * @return int|null an exit code when the command should stop, null to carry on to the re-cut
     */
    private function applyRecordedAnswers(MediaProcessingLog $processingLog, callable $inspect, array &$changes): ?int
    {
        $answers = app(AnswerServiceStructureEnsembleQuestion::class);

        try {
            $preview = $inspect(fn (): array => $answers->previewRecorded($processingLog));
        } catch (RuntimeException|InvalidArgumentException $exception) {
            $this->error('Cannot replay the recorded answers: '.$exception->getMessage());

            return self::FAILURE;
        }

        if ($preview['passes'] !== true) {
            $this->error('The recorded answers do not pass structural validation ('.implode(', ', $preview['failure_codes']).'); nothing was changed.');

            return self::FAILURE;
        }

        if ($preview['losing_media'] !== []) {
            foreach ($preview['losing_media'] as $lost) {
                $this->line(sprintf('Would lose: section %d (%s %.1fs - %.1fs) holds cut media that no section of the answered structure matches.', $lost['id'], $lost['section_type'], $lost['start_time'], $lost['end_time']));
            }

            $this->error('Applying the answers would delete that media; nothing was changed. Settle those sections first.');

            return self::FAILURE;
        }

        $sermonSpans = array_values(array_map(
            static fn (array $section): string => sprintf('%.1fs - %.1fs', (float) $section['start_time'], (float) $section['end_time']),
            array_filter($preview['structure']['sections'] ?? [], static fn (mixed $section): bool => is_array($section) && ($section['type'] ?? null) === ServiceSectionType::Sermon->value),
        ));
        $this->line('Answers:  structure passes; sermon section(s) in the answered structure: '.($sermonSpans === [] ? 'none' : implode(', ', $sermonSpans)));
        $changes = $this->answerChanges($processingLog, $preview['structure']['sections'] ?? []);

        foreach ($changes as $change) {
            $this->line(sprintf(
                'Answers:  %s %s %.1fs - %.1fs',
                $change['change'] === 'replaced' ? "replace section {$change['id']}" : 'add',
                $change['section_type'],
                $change['start_time'],
                $change['end_time'],
            ));
        }

        if ($changes === []) {
            $this->line('Answers:  the sections already match the answered structure.');
        }

        if ($this->option('dry-run')) {
            return null;
        }

        if (! $this->option('yes') && ! $this->confirm('Write these sections from the recorded answers, then re-cut and republish the sermon?', false)) {
            $this->line('Aborted.');

            return self::SUCCESS;
        }

        try {
            $inspect(fn (): array => $answers->applyRecorded($processingLog));
        } catch (RuntimeException|InvalidArgumentException $exception) {
            $this->error('Could not apply the recorded answers: '.$exception->getMessage());

            return self::FAILURE;
        }

        $processingLog->refresh();
        $this->line('Answers:  applied to the sections.');

        return null;
    }

    /**
     * The sections the answered structure would replace, and the ones it would add, matched by
     * type and span as the section sync matches them.
     *
     * @param  array<mixed>  $answered
     * @return list<array{id: int|null, section_type: string, start_time: float, end_time: float, change: string}>
     */
    private function answerChanges(MediaProcessingLog $processingLog, array $answered): array
    {
        $answeredIdentities = [];

        foreach ($answered as $section) {
            if (is_array($section) && is_numeric($section['start_time'] ?? null) && is_numeric($section['end_time'] ?? null)) {
                $answeredIdentities[] = ServiceSectionSyncService::materialIdentity([
                    'section_type' => (string) ($section['type'] ?? ''),
                    'start_time' => (float) $section['start_time'],
                    'end_time' => (float) $section['end_time'],
                ]);
            }
        }

        $changes = [];
        $current = [];

        foreach ($processingLog->serviceSections()->orderBy('start_time')->orderBy('id')->get() as $section) {
            $identity = ServiceSectionSyncService::materialIdentity([
                'section_type' => $section->section_type->value,
                'start_time' => (float) $section->start_time,
                'end_time' => (float) $section->end_time,
            ]);
            $current[] = $identity;

            if (! in_array($identity, $answeredIdentities, true)) {
                $changes[] = ['id' => $section->id, 'section_type' => $section->section_type->value, 'start_time' => (float) $section->start_time, 'end_time' => (float) $section->end_time, 'change' => 'replaced'];
            }
        }

        foreach ($answered as $section) {
            if (! is_array($section) || ! is_numeric($section['start_time'] ?? null) || ! is_numeric($section['end_time'] ?? null)) {
                continue;
            }

            $identity = ServiceSectionSyncService::materialIdentity([
                'section_type' => (string) ($section['type'] ?? ''),
                'start_time' => (float) $section['start_time'],
                'end_time' => (float) $section['end_time'],
            ]);

            if (! in_array($identity, $current, true)) {
                $changes[] = ['id' => null, 'section_type' => (string) ($section['type'] ?? ''), 'start_time' => (float) $section['start_time'], 'end_time' => (float) $section['end_time'], 'change' => 'added'];
            }
        }

        return $changes;
    }

    /**
     * @param  list<array{id: int|null, section_type: string, start_time: float, end_time: float, change: string}>  $changes
     * @param  array<mixed>  $selectedSectionIds
     */
    private function reportPlanAgainstAnswers(array $changes, array $selectedSectionIds): void
    {
        $touched = array_values(array_filter(
            array_column($changes, 'id'),
            static fn (mixed $id): bool => $id !== null && in_array($id, $selectedSectionIds, true),
        ));

        $this->line($touched === []
            ? 'Plan:     from the current sections; the answers replace none of the sections it cuts from.'
            : 'Plan:     from the current sections; the answers replace section(s) '.implode(', ', $touched).' that it cuts from, so the real run re-resolves the plan after writing them and it may differ.');
    }

    /** A dry run whose plan rests on sections the answers would change cannot decide the outcome. */
    private function provisionalStop(string $reason): int
    {
        $this->warn("Plan:     {$reason} The answers change this run's sections, so the real run decides after writing them; if the plan still stops then, the sections stay answered and the run stays held.");
        $this->info('Dry run: the answers were not written and nothing was dispatched.');

        return self::SUCCESS;
    }

    private function stopWithAnswersWritten(bool $answersApplied): int
    {
        if ($answersApplied) {
            $this->line('Answers:  were written to the sections; nothing was re-cut, so the run stays held until this plan can be cut.');
        }

        return self::FAILURE;
    }

    /** The previous cut as ExtractSermon recorded it, every segment of a joined cut included. */
    private function recordedCut(MediaProcessingLog $processingLog): string
    {
        $recorded = $processingLog->processing_metadata?->raw['sermon_extraction_plan']['segments'] ?? null;

        if (is_array($recorded) && $recorded !== [] && array_all($recorded, static fn (mixed $segment): bool => is_array($segment)
            && is_numeric($segment['start_time'] ?? null) && is_numeric($segment['end_time'] ?? null))) {
            /** @var list<array{start_time: float, end_time: float}> $recorded */
            return $this->spans($recorded);
        }

        if ($processingLog->sermon_start_time === null || $processingLog->sermon_end_time === null) {
            return 'no cut recorded';
        }

        return sprintf('%.1fs - %.1fs (run bounds; no extraction plan recorded)', (float) $processingLog->sermon_start_time, (float) $processingLog->sermon_end_time);
    }

    /** @param  array<int, array{start_time: float|int|string, end_time: float|int|string}>  $segments */
    private function spans(array $segments): string
    {
        return implode(' + ', array_map(
            static fn (array $segment): string => sprintf('%.1fs - %.1fs', (float) $segment['start_time'], (float) $segment['end_time']),
            $segments,
        ));
    }

    /** @param  array<mixed>  $selectedSectionIds */
    private function plannedSections(MediaProcessingLog $processingLog, array $selectedSectionIds): string
    {
        $ids = array_values(array_filter($selectedSectionIds, 'is_int'));

        if ($ids === []) {
            return 'none named';
        }

        $sections = $processingLog->serviceSections()->whereKey($ids)->get()->keyBy('id');

        return implode(' → ', array_map(
            static function (int $id) use ($sections): string {
                $section = $sections->get($id);

                return $section instanceof ServiceSection
                    ? sprintf('%s %d (%.1fs - %.1fs)', $section->section_type->label(), $id, (float) $section->start_time, (float) $section->end_time)
                    : "section {$id}";
            },
            $ids,
        ));
    }

    private function heldSermonOf(MediaProcessingLog $processingLog, int $sectionId): ?ServiceSection
    {
        $section = $processingLog->serviceSections()
            ->whereKey($sectionId)
            ->where('section_type', ServiceSectionType::Sermon->value)
            ->first();

        if (! $section instanceof ServiceSection) {
            return null;
        }

        return HoldSectionForContentReview::isHeld($section->metadata->reviewFlags ?? []) ? $section : null;
    }

    private function suggestHeldSermons(MediaProcessingLog $processingLog): void
    {
        $processingLog->serviceSections()
            ->where('section_type', ServiceSectionType::Sermon->value)
            ->orderBy('section_order')
            ->get()
            ->filter(fn (ServiceSection $section): bool => HoldSectionForContentReview::isHeld($section->metadata->reviewFlags ?? []))
            ->each(fn (ServiceSection $section) => $this->line(sprintf(
                'Section %d is a content-held sermon (%.1fs - %.1fs). If its span is right, re-run with --held-section=%d; the hold stays.',
                $section->id,
                (float) $section->start_time,
                (float) $section->end_time,
                $section->id,
            )));
    }
}
