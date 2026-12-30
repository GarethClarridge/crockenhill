<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\ProcessingStatus;
use App\Enums\SermonPublicationState;
use App\Enums\ServiceSectionType;
use App\Jobs\PrepareSectionPublicationCandidates;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\HistoricMedia\HistoricStagingContextRegistry;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Re-cut a finished run's section clips (songs and talks) and nothing else.
 *
 * Candidate preparation re-cuts a clip whose media signature has changed and keeps the rest, so
 * this is the cheap way to bring clips up to date with an operator's edges or a moved section.
 * `sermons:re-extract` gets there too, but re-cuts the whole sermon first: on 10-24 that was 82
 * of the 95 minutes nineteen songs' recorded starts took. A published song's clip is refreshed
 * in place.
 *
 * `--section` names a song or talk to cut again although its cut has not moved, for a change to how
 * sound is treated, which the media signature does not record.
 */
class RecutSectionCandidatesCommand extends Command
{
    protected $signature = 'sections:recut
                            {processing_ids* : The processing IDs of the runs whose clips to re-cut}
                            {--section=* : A song or talk section ID to cut again even though its cut has not moved}
                            {--dry-run : Report what would be dispatched without dispatching}';

    protected $description = "Re-cut a finished run's song and talk clips without re-cutting its sermon";

    public function handle(HistoricStagingContextRegistry $stagingContextRegistry): int
    {
        $refused = 0;
        $named = $this->namedSections();

        if ($named === null) {
            return self::FAILURE;
        }

        foreach ((array) $this->argument('processing_ids') as $processingId) {
            $refusal = $this->refusal((string) $processingId, $stagingContextRegistry);

            if ($refusal !== null) {
                $this->error("{$processingId}: {$refusal}");
                $refused++;

                continue;
            }

            $run = MediaProcessingLog::query()->where('processing_id', $processingId)->firstOrFail();
            $recutSectionIds = array_values($named->where('media_processing_log_id', $run->id)->map(static fn (ServiceSection $section): int => $section->id)->all());
            $always = $recutSectionIds === [] ? '' : ' Cut again even if unmoved: '.implode(', ', $recutSectionIds).'.';

            if ($this->option('dry-run')) {
                $this->line("{$processingId}: would re-cut its clips.{$always}");

                continue;
            }

            PrepareSectionPublicationCandidates::dispatchStandalone($run, $recutSectionIds);
            $this->info("{$processingId}: re-cut dispatched.{$always}");
        }

        return $refused === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The sections named to be cut again, or null when one cannot be: nothing is dispatched then.
     *
     * @return Collection<int, ServiceSection>|null
     */
    private function namedSections(): ?Collection
    {
        $ids = array_map(strval(...), (array) $this->option('section'));
        $sections = ServiceSection::query()
            ->with('publishedSermon')
            ->whereIn('id', array_filter($ids, ctype_digit(...)))
            ->whereIn('section_type', [ServiceSectionType::Song->value, ServiceSectionType::ShortTalk->value])
            ->whereHas('processingLog', fn (Builder $query): Builder => $query->whereIn('processing_id', (array) $this->argument('processing_ids')))
            ->get();
        $valid = true;

        foreach ($ids as $id) {
            $section = $sections->first(static fn (ServiceSection $section): bool => (string) $section->id === $id);

            if ($section === null) {
                $this->error("Section {$id} is not a song or talk of these runs.");
                $valid = false;
            } elseif ($section->section_type === ServiceSectionType::ShortTalk
                && $section->publishedSermon?->publication_state === SermonPublicationState::Published) {
                $this->error("Section {$id} is a talk that is already public; a re-cut would not replace it.");
                $valid = false;
            }
        }

        return $valid ? $sections : null;
    }

    private function refusal(string $processingId, HistoricStagingContextRegistry $stagingContextRegistry): ?string
    {
        $processingLog = MediaProcessingLog::query()->where('processing_id', $processingId)->first();

        if (! $processingLog instanceof MediaProcessingLog) {
            return 'no processing run has this ID.';
        }

        if (! $processingLog->isWholeServiceRun()) {
            return 'only a whole-service run has section clips.';
        }

        if ($processingLog->status === ProcessingStatus::Processing) {
            return 'the run is still processing; its chain prepares the clips.';
        }

        if ($processingLog->serviceSections()->count() === 0) {
            return 'the run has no service sections.';
        }

        $sourcePath = (string) $processingLog->source_file_path;
        $exists = static fn (): bool => $sourcePath !== ''
            && Storage::disk((string) config('media-processing.storage.temp_disk'))->exists($sourcePath);
        $stagingContext = $processingLog->historicStagingContext();
        $sourceExists = $stagingContext === null ? $exists() : (bool) $stagingContextRegistry->within($stagingContext, $exists);

        if (! $sourceExists) {
            return "the source media is gone ({$sourcePath}); restage it with `historic-import:restage-source` first.";
        }

        return null;
    }
}
