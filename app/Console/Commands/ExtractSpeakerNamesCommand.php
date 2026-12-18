<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\RecordSpeakerNameExtraction;
use App\Contracts\SpeakerNameExtractor;
use App\Data\SpeakerNameDocument;
use App\Enums\MediaType;
use App\Models\InboundEmail;
use App\Models\MediaProcessingLog;
use App\Services\Preacher\SpeakerNameDocumentBuilder;
use Illuminate\Console\Command;
use Illuminate\Support\LazyCollection;
use Throwable;

/**
 * Reads who services' own words name as speaking (video plan §4.1f W12 step 3; register P9).
 *
 * Standing route over finished runs and order-of-service emails, not a one-shot: weekly
 * services and a later rota reuse it. The default is a free preview that counts documents and
 * input size and calls nothing; `--apply` makes the paid calls and stores the mentions. It
 * assigns no preacher, changes no section and dispatches no processing.
 */
class ExtractSpeakerNamesCommand extends Command
{
    protected $signature = 'speakers:extract-names
        {--run=* : Explicit run IDs (repeatable)}
        {--transcripts : Read finished runs\' service transcripts}
        {--emails : Read order-of-service emails}
        {--from= : Earliest service date (YYYY-MM-DD)}
        {--to= : Latest service date (YYYY-MM-DD)}
        {--limit= : Stop after this many documents that need reading}
        {--apply : Make the paid calls and store mentions; the default is a free preview}';

    protected $description = 'Preview or extract the speakers each service transcript and order-of-service email names';

    public function handle(SpeakerNameDocumentBuilder $documents, SpeakerNameExtractor $extractor, RecordSpeakerNameExtraction $recorder): int
    {
        $from = $this->dateOption('from');
        $to = $this->dateOption('to');
        $limit = $this->option('limit');
        if ($from === false || $to === false || ($limit !== null && (! ctype_digit((string) $limit) || (int) $limit < 1))) {
            $this->error('Dates must be YYYY-MM-DD and --limit a positive integer.');

            return self::FAILURE;
        }

        $runIds = array_values(array_map(intval(...), (array) $this->option('run')));
        $readTranscripts = $runIds !== [] || (bool) $this->option('transcripts') || ! (bool) $this->option('emails');
        $readEmails = $runIds === [] && ((bool) $this->option('emails') || ! (bool) $this->option('transcripts'));
        $apply = (bool) $this->option('apply');
        $limit = $limit === null ? null : (int) $limit;

        $counts = ['selected' => 0, 'empty' => 0, 'out_of_range' => 0, 'current' => 0, 'to_read' => 0,
            'stored' => 0, 'unchanged' => 0, 'failed' => 0, 'mentions' => 0, 'characters' => 0];
        $failedAny = false;

        foreach ($this->documents($documents, $readTranscripts, $readEmails, $runIds) as $document) {
            $counts['selected']++;
            if ($document->isEmpty()) {
                $counts['empty']++;

                continue;
            }
            if (($from !== null && ($document->date === null || $document->date < $from))
                || ($to !== null && ($document->date === null || $document->date > $to))) {
                $counts['out_of_range']++;

                continue;
            }
            if ($recorder->isCurrent($document)) {
                $counts['current']++;

                continue;
            }
            if ($limit !== null && $counts['to_read'] >= $limit) {
                break;
            }
            $counts['to_read']++;
            $counts['characters'] += $document->characterCount();

            if (! $apply) {
                continue;
            }

            try {
                $reading = $extractor->read($document);
                $outcome = $recorder->record($document, $reading);
                $counts[$reading->failedReading() ? 'failed' : $outcome]++;
                $counts['mentions'] += count($reading->mentions);
                $this->line(sprintf('%s %d %s: %s, %d mention(s)%s', $document->sourceType, $document->sourceId,
                    $document->date ?? 'undated', $outcome, count($reading->mentions),
                    $reading->failedReading() ? ' (failed: '.$reading->reason.')' : ''));
            } catch (Throwable $exception) {
                $failedAny = true;
                $counts['failed']++;
                $this->error(sprintf('%s %d failed: %s', $document->sourceType, $document->sourceId, $exception->getMessage()));
            }
        }

        $this->table(['measure', 'count'], collect($counts)->map(fn (int $value, string $key): array => [$key, $value])->values()->all());
        $this->info(sprintf('%s finished. About %d input tokens for the documents to read.',
            $apply ? 'Apply' : 'Preview (no calls made)', (int) ceil($counts['characters'] / 4)));

        return $failedAny ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  list<int>  $runIds
     * @return LazyCollection<int, SpeakerNameDocument>
     */
    private function documents(SpeakerNameDocumentBuilder $documents, bool $readTranscripts, bool $readEmails, array $runIds): LazyCollection
    {
        return LazyCollection::make(function () use ($documents, $readTranscripts, $readEmails, $runIds) {
            if ($readTranscripts) {
                $runs = MediaProcessingLog::query()->notSuperseded()
                    ->where('processing_type', MediaType::Livestream->value)
                    ->when($runIds !== [], fn ($query) => $query->whereKey($runIds))
                    ->with('churchService')
                    ->orderBy('id');
                foreach ($runs->lazyById() as $run) {
                    if ($run->isExcluded()) {
                        continue;
                    }
                    yield $documents->forRun($run);
                }
            }

            if ($readEmails) {
                foreach (InboundEmail::query()->orderBy('id')->lazyById() as $email) {
                    yield $documents->forEmail($email);
                }
            }
        });
    }

    private function dateOption(string $name): string|false|null
    {
        $value = $this->option($name);
        if ($value === null) {
            return null;
        }

        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : false;
    }
}
