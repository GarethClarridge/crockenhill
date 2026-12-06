<?php

declare(strict_types=1);

namespace App\Services\HistoricMedia;

use App\Actions\RetranscribeForCorpusRerun;
use App\Enums\ProcessingStatus;
use App\Exceptions\MediaTimingCheckFailed;
use App\Exceptions\VideoProcessingException;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\SongVideo;
use App\Services\Media\RecordedVideoOutput;
use App\Support\CanonicalJson;
use App\Support\PublicationCandidate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Observe one corpus re-run against its frozen custody baseline.
 *
 * Delete once the corpus re-run's batches are accepted, alongside its other instruments.
 */
final class HistoricRerunWatch
{
    public const LOST_DRAW_RATE = 0.10;

    /** The lost-draw rate is not read below this many ensembles, where one loss is already 10%+. */
    public const LOST_DRAW_MINIMUM_ENSEMBLES = 10;

    public const PROBED_DISKS = ['historic_staging', 'historic_temp', 'historic_quarantine'];

    private const LOST_DRAW_STATUSES = ['unavailable', 'interrupted'];

    private const PENDING_MINUTES = 30;

    private const REPEATED_FAILURE_MEMBERS = 2;

    public function __construct(
        private readonly HistoricRerunState $state,
        private readonly HistoricRerunDiff $diff,
        private readonly HistoricProcessingThroughput $throughput,
        private readonly HistoricStagingContextRegistry $staging,
        private readonly StagedSourceVerification $source,
        private readonly HistoricRoundStorage $storage,
        private readonly RecordedVideoOutput $outputs,
    ) {}

    /**
     * The state a watch starts from: when it began, and the published files already missing
     * then, which are reported but cannot be what this pass lost.
     *
     * @return array{started_at: string, missing_at_start: list<string>}
     */
    public function begin(HistoricRerunSnapshot $snapshot): array
    {
        $startedAt = now()->toIso8601String();
        foreach (self::PROBED_DISKS as $disk) {
            if ($this->storage->probe($disk) !== null) {
                return ['started_at' => $startedAt, 'missing_at_start' => []];
            }
        }

        return [
            'started_at' => $startedAt,
            'missing_at_start' => array_column($this->files($snapshot)['missing'], 'label'),
        ];
    }

    /**
     * @param  array{started_at: string, missing_at_start: list<string>, acknowledged?: list<string>, parked?: list<int>}  $state
     * @param  array<string, array<string, mixed>>  $previous
     * @return array{stops: list<string>, warnings: list<string>, exceptions: array<string, array<string, mixed>>, held_stages: array<string, bool>, excluded_runs: list<int>, member_stages: array<int, string>, progress: array<string, mixed>}
     */
    public function check(HistoricRerunSnapshot $snapshot, array $state, float $minimumFreeGigabytes, array $previous = [], float $reservedHeadroom = 0): array
    {
        $since = Carbon::parse($state['started_at']);
        $checkedAt = now();
        $conditions = [];
        $diskUnverified = false;
        $capacity = ['internal disk' => $this->storage->freeGigabytes()];

        foreach (self::PROBED_DISKS as $disk) {
            $problem = $this->storage->probe($disk);
            if ($problem !== null) {
                $diskUnverified = true;
                $finding = $this->finding('disk_probe', "{$disk}: {$problem}", 'hold', [], null, ['disk' => $disk], $disk);
                if (($previous[$finding['id']]['active'] ?? false) === true) {
                    $finding['action'] = 'pause';
                }

                $conditions[] = $finding;
            } elseif (config("filesystems.disks.{$disk}.driver") === 'local') {
                $capacity[$disk] = $this->storage->freeGigabytes($disk);
            }
        }

        [$custody, $runs, $memberStages] = $this->custody($snapshot, $state['parked'] ?? [], $diskUnverified);
        $conditions = [...$conditions, ...$custody];

        ['missing' => $missing, 'pending' => $pending, 'unsettled' => $unsettled] = $diskUnverified
            ? ['missing' => [], 'pending' => [], 'unsettled' => []]
            : $this->files($snapshot, $memberStages);
        foreach ($unsettled as $file) {
            $conditions[] = $this->finding($file['kind'], "run {$file['run_id']}: {$file['label']}", 'isolate', [$file['run_id']], 'cut', $file, CanonicalJson::hash([$file['kind'], $file['run_id'], $file['disk'], $file['path']]));
        }

        foreach ($pending as $file) {
            $conditions[] = $this->finding('promotion_pending', "published file still in staging: {$file['label']} (pending: its chain is still running)", 'pending', [$file['run_id']], 'cut', [...$file, 'expected_transition' => 'promotion'], CanonicalJson::hash($file));
        }

        foreach ($missing as $file) {
            if (in_array($file['label'], $state['missing_at_start'], true)) {
                continue;
            }

            $run = MediaProcessingLog::find($file['run_id']);
            $priorFiles = $this->priorCopies($snapshot->runs[$file['run_id']], $file);
            $reproducible = ! $file['public'] && $this->copiesSurvive($run, $priorFiles);
            $conditions[] = $this->finding('bound_file_missing', "published file missing: {$file['label']}", $reproducible || $file['in_staging'] ? 'isolate' : 'pause', [$file['run_id']], 'cut', [...$file, 'verified_repairable' => $reproducible], CanonicalJson::hash($file));
        }

        $failedJobs = DB::table('failed_jobs')->where('failed_at', '>=', $since)->orderBy('id')->get(['uuid', 'queue', 'payload', 'exception', 'failed_at']);
        $repeated = [];
        foreach ($failedJobs as $job) {
            $payload = json_decode((string) $job->payload, true);
            $name = $payload['displayName'] ?? 'unknown job';
            $exception = explode("\n", (string) $job->exception, 2)[0];
            $type = explode(':', $exception, 2)[0];
            $timing = $type === MediaTimingCheckFailed::class
                || ($type === VideoProcessingException::class && str_contains($exception, '/SourceAwareMediaTimingChecker.php:'));
            $failure = sprintf('job failed on %s: %s — %s', $job->queue, $name, $exception);
            $runIds = QueuedRunJobs::runsNamedBy($payload);
            $members = array_values(array_intersect($runIds, $snapshot->membership));
            $stage = $timing ? 'cut' : $this->failedDispatchStage($snapshot, $members, $job->failed_at) ?? $this->dispatchStageForQueue($job->queue);
            $acknowledged = in_array($job->uuid, $state['acknowledged'] ?? [], true);

            if ($runIds !== [] && $members === []) {
                $failure .= ' (run '.implode(', ', $runIds).' is not in this pass)';
            }

            $conditions[] = $this->finding('job_failed', $failure, $members === [] || $acknowledged ? 'review' : 'isolate', $members, $stage, [
                'event_id' => $job->uuid,
                'queue' => $job->queue,
                'job' => $name,
                'exception_type' => $timing ? MediaTimingCheckFailed::class : $type,
                'failed_at' => $job->failed_at,
                'acknowledged' => $acknowledged,
            ], key: $job->uuid);

            if (! $acknowledged && $stage !== null && count($members) === 1) {
                $key = CanonicalJson::hash([$stage, $name, $timing ? MediaTimingCheckFailed::class : $type, $timing ? null : $exception]);
                $repeated[$key] ??= ['stage' => $stage, 'job' => $name, 'members' => [], 'event_ids' => []];
                $repeated[$key]['members'] = [...$repeated[$key]['members'], ...$members];
                $repeated[$key]['event_ids'][] = $job->uuid;
            }
        }

        foreach ($repeated as $key => $failure) {
            $members = array_values(array_unique($failure['members']));
            $services = array_unique(array_map(static fn (int $member): string => isset($snapshot->runs[$member]['church_service_id'])
                ? 'service:'.$snapshot->runs[$member]['church_service_id'] : 'run:'.$member, $members));
            if (count($services) >= self::REPEATED_FAILURE_MEMBERS) {
                $conditions[] = $this->finding('failure_repeated', "Repeated {$failure['job']} failures on independent members", 'hold', $members, $failure['stage'], $failure, $key);
            }
        }

        $draws = $this->draws($snapshot, $since);
        if ($draws['ensembles'] >= self::LOST_DRAW_MINIMUM_ENSEMBLES && $draws['losing'] / $draws['ensembles'] > self::LOST_DRAW_RATE) {
            $conditions[] = $this->finding('lost_draws', sprintf('%d of %d ensembles lost a draw after the retry (bar %d%%)', $draws['losing'], $draws['ensembles'], (int) (self::LOST_DRAW_RATE * 100)), 'hold', [], 'detection', $draws);
        }

        foreach ($capacity as $volume => $free) {
            $key = $volume === 'internal disk' ? '' : $volume;
            if ($free === null) {
                $conditions[] = $this->finding('capacity_unavailable', "{$volume} capacity could not be read", 'hold', evidence: ['volume' => $volume], key: $key);
            } elseif ($free < $minimumFreeGigabytes) {
                $conditions[] = $this->finding('low_capacity', sprintf('%s has %.1f GB free (stop below %.1f)', $volume, $free, $minimumFreeGigabytes), 'pause', evidence: ['volume' => $volume, 'free_gb' => $free, 'floor_gb' => $minimumFreeGigabytes], key: $key);
            } elseif ($free < $minimumFreeGigabytes + $reservedHeadroom) {
                $conditions[] = $this->finding('reserved_headroom', sprintf('%s has %.1f GB free; reserving %.1f GB above the floor for jobs already taken', $volume, $free, $reservedHeadroom), 'hold', evidence: ['volume' => $volume, 'free_gb' => $free], key: $key);
            }
        }

        $freeGigabytes = $capacity['internal disk'];

        $exceptions = $this->exceptions($conditions, $previous, $checkedAt, $diskUnverified);
        $active = array_filter($exceptions, static fn (array $exception): bool => $exception['active']);
        $stops = [];
        $warnings = [];
        $heldStages = array_fill_keys(HistoricRoundDispatch::STAGES, false);
        $excluded = $state['parked'] ?? [];

        foreach ($active as $finding) {
            if ($finding['action'] === 'pause') {
                $stops[] = $finding['message'];
            } else {
                $warnings[] = $finding['message'];
            }

            if (in_array($finding['action'], ['pause', 'hold'], true)) {
                foreach ($heldStages as $stage => $held) {
                    $heldStages[$stage] = $held || $finding['stage'] === null || $finding['stage'] === $stage || $finding['action'] === 'pause';
                }
            }

            if ($finding['action'] === 'isolate') {
                $excluded = [...$excluded, ...$finding['members']];
            }
        }

        return [
            'stops' => $stops,
            'warnings' => $warnings,
            'exceptions' => $exceptions,
            'held_stages' => $heldStages,
            'excluded_runs' => array_values(array_unique($excluded)),
            'member_stages' => $memberStages,
            'progress' => [
                'checked_at' => $checkedAt->toIso8601String(),
                'check_started_ms' => $checkedAt->getTimestampMs(),
                'members' => count($snapshot->membership),
                'runs' => $runs,
                'failed_jobs_since_start' => count($failedJobs),
                'draws' => $draws,
                'published_files_missing_at_start' => count($state['missing_at_start']),
                'internal_free_gb' => $freeGigabytes === null ? null : round($freeGigabytes, 1),
                'shared_free_gb' => array_diff_key($capacity, ['internal disk' => null]),
            ],
        ];
    }

    /** @param list<int> $members */
    private function failedDispatchStage(HistoricRerunSnapshot $snapshot, array $members, string $failedAt): ?string
    {
        if (count($members) !== 1) {
            return null;
        }

        $run = MediaProcessingLog::find($members[0]);
        $failure = Carbon::parse($failedAt);

        foreach (array_reverse($run?->corpusRerunStamps() ?? []) as $stamp) {
            if (! $snapshot->stampedOnItsCode($stamp) || ! is_string($stamp['dispatched_at'] ?? null)
                || Carbon::parse($stamp['dispatched_at'])->gt($failure)) {
                continue;
            }

            if (is_string($stamp['extraction_dispatched_at'] ?? null)
                && Carbon::parse($stamp['extraction_dispatched_at'])->lte($failure)) {
                return 'cut';
            }

            return RetranscribeForCorpusRerun::transcribedOnly($stamp) ? 'transcription' : 'detection';
        }

        return null;
    }

    private function dispatchStageForQueue(string $queue): ?string
    {
        $stages = array_keys($this->throughput->configuredQueues(), $queue, true);

        return match ($stages) {
            ['ffmpeg'] => 'cut',
            ['whisper'] => 'transcription',
            ['llm'] => 'detection',
            default => null,
        };
    }

    /**
     * @param  list<int>  $members
     * @param  array<string, mixed>  $evidence
     * @return array<string, mixed>
     */
    private function finding(string $kind, string $message, string $action, array $members = [], ?string $stage = null, array $evidence = [], int|string|null $key = null): array
    {
        return [
            'id' => $kind.':'.($key ?? implode(',', $members)),
            'kind' => $kind,
            'stage' => $stage,
            'members' => $members,
            'action' => $action,
            'message' => $message,
            'evidence' => $evidence,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $conditions
     * @param  array<string, array<string, mixed>>  $previous
     * @return array<string, array<string, mixed>>
     */
    private function exceptions(array $conditions, array $previous, Carbon $checkedAt, bool $diskUnverified): array
    {
        $exceptions = $previous;
        $now = $checkedAt->toIso8601String();

        foreach ($conditions as $finding) {
            $id = $finding['id'];
            $prior = $previous[$id] ?? [];
            $activeSince = ($prior['active'] ?? false) ? $prior['active_since'] : $now;
            if ($finding['action'] === 'pending' && Carbon::parse($activeSince)->addMinutes(self::PENDING_MINUTES)->lte($checkedAt)) {
                $finding['action'] = 'isolate';
                $finding['message'] .= ' — transition overdue';
            }

            $exceptions[$id] = [
                ...$finding,
                'active' => true,
                'first_seen' => $prior['first_seen'] ?? $now,
                'active_since' => $activeSince,
                'last_seen' => $now,
                'cleared_at' => null,
            ];
        }

        $activeIds = array_fill_keys(array_column($conditions, 'id'), true);
        foreach ($exceptions as $id => &$exception) {
            $storageFinding = in_array($exception['kind'], ['promotion_pending', 'bound_file_missing', 'derived_media_missing'], true);
            if (! isset($activeIds[$id]) && ! ($diskUnverified && $storageFinding)) {
                $exception['active'] = false;
                $exception['cleared_at'] ??= $now;
            }
        }

        return $exceptions;
    }

    /**
     * Every queue a worker in this application reads, so a stop halts all of them.
     *
     * @return list<string>
     */
    public function queues(): array
    {
        // Horizon's supervisors name the queues the local workers read, `sermon-processing` among them.
        $supervised = collect((array) config('horizon.defaults', []))->pluck('queue')->flatten()->all();

        $queues = [
            ...array_values($this->throughput->configuredQueues()),
            ...array_values((array) config('media-processing.queues', [])),
            ...$supervised,
        ];

        return array_values(array_unique(array_filter($queues, 'is_string')));
    }

    /**
     * @return array{paused: list<string>, errors: array<string, string>, reserved: array<string, int>}
     */
    public function pauseWorkers(): array
    {
        $connection = (string) config('queue.default');
        $paused = [];
        $errors = [];
        $reserved = [];

        foreach ($this->queues() as $queue) {
            $name = "{$connection}:{$queue}";
            try {
                if (! Queue::isPaused($connection, $queue)) {
                    Queue::pause($connection, $queue);
                }
                if (! Queue::isPaused($connection, $queue)) {
                    $errors[$name] = 'pause could not be verified';

                    continue;
                }
                $paused[] = $name;
                $reserved[$name] = Queue::connection($connection)->reservedSize($queue);
            } catch (Throwable $exception) {
                $errors[$name] = $exception->getMessage();
            }
        }

        return ['paused' => $paused, 'errors' => $errors, 'reserved' => $reserved];
    }

    /**
     * @param  list<int>  $parked
     * @return array{list<array<string, mixed>>, array<string, int>, array<int, string>}
     */
    private function custody(HistoricRerunSnapshot $snapshot, array $parked, bool $diskUnverified): array
    {
        $conditions = [];
        $runs = ['transcribed_only' => 0, 'detected' => 0, 'cut' => 0, 'processing' => 0, 'parked' => 0, 'held_or_failed' => 0, 'not_started' => 0];
        $memberStages = [];

        foreach ($snapshot->membership as $runId) {
            $run = MediaProcessingLog::find($runId);
            $result = $this->diff->compare($snapshot->runs[$runId], $run instanceof MediaProcessingLog ? $this->state->capture($run) : null);
            $stage = $run instanceof MediaProcessingLog ? $this->stage($run, $snapshot) : null;

            foreach ($result['conditions'] as $condition) {
                $kind = $condition['kind'];
                if ($diskUnverified && $kind === 'derived_media_missing') {
                    continue;
                }
                $evidence = $condition['evidence'];
                $members = [$runId];
                if ($kind === 'superseded' && is_int($evidence['superseded_by'] ?? null)) {
                    $members[] = $evidence['superseded_by'];
                }

                $action = match ($kind) {
                    'run_missing', 'hold_dropped', 'unexpected_public', 'untracked_publication' => 'pause',
                    'superseded' => $stage === 'processing' ? 'pending' : 'isolate',
                    // A refusal the pass inherited says nothing about it until this pass has cut the run.
                    'cut_refused' => $evidence['at_snapshot'] && $stage !== 'cut' ? 'review' : 'isolate',
                    'held_cut', 'awaiting_review' => 'isolate',
                    'run_status' => $stage === 'held_or_failed' ? 'isolate' : 'review',
                    'derived_media_missing' => ($condition['pending'] ?? false) ? 'review'
                        : $this->missingDerivedMediaAction($run, $evidence, $stage),
                    default => 'review',
                };
                if ($kind === 'run_status' && $stage === 'processing') {
                    continue;
                }

                $message = "run {$runId}: {$condition['message']}".($action === 'pending' ? ' (pending: its chain is still running)' : '');
                $assetId = $evidence['hold_key'] ?? $evidence['song_video_id'] ?? $evidence['sermon_id'] ?? $condition['section_id'] ?? '';
                $conditions[] = $this->finding($kind, $message, $action, $members, $condition['stage'], [...$evidence, 'section_id' => $condition['section_id'], 'run_stage' => $stage], $runId.':'.$assetId);
            }

            if ($stage !== null) {
                $stage = in_array($stage, ['processing', 'not_started'], true) && in_array($runId, $parked, true) ? 'parked' : $stage;
                $runs[$stage]++;
                $memberStages[$runId] = $stage;
            }
        }

        return [$conditions, $runs, $memberStages];
    }

    /** @param array<string, mixed> $evidence */
    private function missingDerivedMediaAction(?MediaProcessingLog $run, array $evidence, ?string $stage): string
    {
        if ($evidence['was_public'] ?? false) {
            return 'pause';
        }

        if ($this->copiesSurvive($run, $evidence['prior_files'] ?? [])) {
            return $stage === 'processing' ? 'pending' : 'isolate';
        }

        return 'pause';
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array{asset: string, asset_id: int, field: string, disk: string, path: string}  $file
     * @return list<array{disk: string, path: string}>
     */
    private function priorCopies(array $before, array $file): array
    {
        $sermon = $before['sermon'] ?? [];
        $sections = is_array($before['sections'] ?? null) ? $before['sections'] : [];
        $prior = match ($file['asset']) {
            'sermon' => ($sermon['id'] ?? null) === $file['asset_id']
                ? [['disk' => $sermon['asset_disk'] ?? null, 'path' => $sermon['files'][$file['field']] ?? null]]
                : [],
            'song video' => [$before['song_files'][$file['asset_id']] ?? []],
            'section' => collect($sections)->firstWhere('id', $file['asset_id'])['media']['files'] ?? [],
            default => [],
        };

        return array_values(array_filter($prior, static fn (array $copy): bool => is_string($copy['disk'] ?? null)
            && is_string($copy['path'] ?? null)
            && ($copy['field'] ?? $file['field']) === $file['field']
            && [$copy['disk'], $copy['path']] !== [$file['disk'], $file['path']]));
    }

    /** @param list<array{disk: string, path: string}> $priorFiles */
    private function copiesSurvive(?MediaProcessingLog $run, array $priorFiles): bool
    {
        $context = $run?->historicStagingContext();
        if ($run === null || $context === null || $priorFiles === []) {
            return false;
        }

        try {
            foreach ($priorFiles as $file) {
                $path = $file['disk'] === $context->stagingDisk ? $context->batchRoot.'/'.$file['path'] : $file['path'];
                if (Storage::disk($file['disk'])->size($path) <= 0) {
                    return false;
                }
            }

            return $this->staging->within($context, fn (): bool => $this->source->refusal($run) === null);
        } catch (Throwable) {
            return false;
        }
    }

    /** Where a member stands in this pass, from its stamps on the snapshot's code and its status. */
    private function stage(MediaProcessingLog $run, HistoricRerunSnapshot $snapshot): string
    {
        $stamps = array_values(array_filter($run->corpusRerunStamps(), $snapshot->stampedOnItsCode(...)));

        if (in_array($run->status, [ProcessingStatus::Processing, ProcessingStatus::Pending, ProcessingStatus::Started], true) && $stamps !== []) {
            return 'processing';
        }

        if ($run->status === ProcessingStatus::Failed && $stamps !== []) {
            return 'held_or_failed';
        }

        $rounds = array_filter($stamps, static fn (array $stamp): bool => ! RetranscribeForCorpusRerun::transcribedOnly($stamp));

        if (array_filter($rounds, static fn (array $stamp): bool => ($stamp['media'] ?? null) === 'extracted') !== []) {
            return 'cut';
        }

        if ($rounds !== []) {
            return 'detected';
        }

        return $stamps === [] ? 'not_started' : 'transcribed_only';
    }

    /**
     * Ensembles drawn for members since the watch began, and how many lost a draw after the
     * one retry the runner makes.
     *
     * @return array{ensembles: int, losing: int}
     */
    private function draws(HistoricRerunSnapshot $snapshot, Carbon $since): array
    {
        $ensembles = 0;
        $losing = 0;

        foreach (MediaProcessingLog::query()->whereIn('id', $snapshot->membership)->get() as $run) {
            foreach ((array) data_get($run->processing_metadata?->toArray() ?? [], 'service_structure_ensemble', []) as $evidence) {
                if (! is_array($evidence) || ! isset($evidence['outcomes'], $evidence['started_at']) || Carbon::parse($evidence['started_at'])->lt($since)) {
                    continue;
                }

                $ensembles++;
                $statuses = array_column((array) $evidence['outcomes'], 'status');

                if (array_intersect($statuses, self::LOST_DRAW_STATUSES) !== []) {
                    $losing++;
                }
            }
        }

        return ['ensembles' => $ensembles, 'losing' => $losing];
    }

    /**
     * @param  array<int, string>  $memberStages  Each member's stage in this pass; a member it has cut answers for where its outputs settled
     * @return array{missing: list<array{label: string, run_id: int, asset: string, asset_id: int, field: string, disk: string, path: string, public: bool, in_staging: bool, record_key: ?string}>, pending: list<array{label: string, run_id: int, asset: string, asset_id: int, field: string, disk: string, path: string, public: bool, in_staging: bool, record_key: ?string}>, unsettled: list<array{kind: string, label: string, run_id: int, asset: string, asset_id: int, field: string, disk: string, path: string, public: bool, record_key: ?string}>}
     */
    private function files(HistoricRerunSnapshot $snapshot, array $memberStages = []): array
    {
        $runs = MediaProcessingLog::query()->whereIn('id', $snapshot->membership)->get(['id', 'processing_id', 'processing_metadata', 'status'])->keyBy('id');
        $runIds = $runs->pluck('id', 'processing_id');
        $files = [];

        $sermons = Sermon::query()->whereIn('livestream_processing_id', $runs->pluck('processing_id')->filter())->whereNotNull('asset_disk')->get();
        foreach ($sermons as $sermon) {
            foreach (['video_file_path', 'audio_file_path'] as $field) {
                $files[] = ['run_id' => $runIds[$sermon->livestream_processing_id], 'asset' => 'sermon', 'asset_id' => $sermon->id, 'field' => $field, 'disk' => (string) $sermon->asset_disk, 'path' => $sermon->{$field}, 'public' => $sermon->publication_state->value === 'published', 'record_key' => null];
            }
        }

        $songVideos = SongVideo::query()
            ->with('serviceSection:id,media_processing_log_id')
            ->whereNotNull('asset_disk')
            ->whereHas('serviceSection', static fn ($query) => $query->whereIn('media_processing_log_id', $runs->keys()))
            ->get();
        foreach ($songVideos as $video) {
            $runId = $video->serviceSection?->media_processing_log_id;
            if ($runId !== null) {
                $files[] = ['run_id' => $runId, 'asset' => 'song video', 'asset_id' => $video->id, 'field' => 'video_file_path', 'disk' => (string) $video->asset_disk, 'path' => $video->video_file_path, 'public' => $video->publication_state->value === 'published', 'record_key' => 'section_'.$video->service_section_id];
            }
        }

        $candidateSections = ServiceSection::query()
            ->whereIn('media_processing_log_id', $runs->keys())
            ->whereNotNull('asset_disk')
            ->where(static fn ($query) => $query->whereNotNull('extracted_video_path')->orWhereNotNull('extracted_audio_path'))
            ->get();
        foreach ($candidateSections as $section) {
            foreach (['extracted_video_path', 'extracted_audio_path'] as $field) {
                $files[] = [
                    'run_id' => $section->media_processing_log_id, 'asset' => 'section', 'asset_id' => $section->id,
                    'field' => $field, 'disk' => $section->extractedAssetDisk(), 'path' => $section->{$field},
                    'public' => $section->publication_status->value === 'published'
                        && ! in_array($section->extractedAssetDisk(), [
                            config('media-processing.storage.historic_staging_disk'),
                            config('media-processing.storage.historic_quarantine_disk'),
                        ], true),
                    'record_key' => $field === 'extracted_video_path' ? 'section_'.$section->id : null,
                ];
            }
        }

        $missing = [];
        $pending = [];
        $unsettled = [];
        $seen = [];
        foreach ($files as $file) {
            $key = CanonicalJson::hash([$file['run_id'], $file['disk'], $file['path']]);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $run = $runs->get($file['run_id']);
            if (! $run instanceof MediaProcessingLog) {
                continue;
            }

            $root = $run->historicStagingContext()?->batchRoot;
            $label = $this->missingFile($file['disk'], $file['path'], $root, "{$file['asset']} {$file['asset_id']} {$file['field']}");
            if ($label === null && is_string($file['path']) && ($memberStages[$file['run_id']] ?? null) === 'cut') {
                $unsettledKind = $this->unsettledOutput($run, $file);
                if ($unsettledKind !== null) {
                    $unsettled[] = [...$file, 'kind' => $unsettledKind, 'label' => $unsettledKind === 'output_left_on_staging'
                        ? "{$file['asset']} {$file['asset_id']} {$file['field']} left on staging ({$file['disk']}:{$file['path']}) after this pass cut it"
                        : "{$file['asset']} {$file['asset_id']} {$file['field']} is bound to {$file['disk']}:{$file['path']} but its output record names another place"];
                }
            }

            if ($label === null || ! is_string($file['path'])) {
                continue;
            }

            $file['label'] = $label;
            $file['in_staging'] = $this->isInStaging($file['path'], $root);
            if (in_array($run->status, [ProcessingStatus::Processing, ProcessingStatus::Pending, ProcessingStatus::Started], true) && $file['in_staging']) {
                $pending[] = $file;
            } else {
                $missing[] = $file;
            }
        }

        return ['missing' => $missing, 'pending' => $pending, 'unsettled' => $unsettled];
    }

    /**
     * Why an output of a member this pass has cut has not settled where promotion puts it: still
     * bound to working staging, or bound somewhere its run's output record does not name. A file
     * found where its row points passed the missing-file check either way, which is how run 956's
     * talk, published after its run promoted, let the canary's cut be approved (2026-12-06).
     *
     * @param  array<string, mixed>  $file
     */
    private function unsettledOutput(MediaProcessingLog $run, array $file): ?string
    {
        if ($file['disk'] === config('media-processing.storage.historic_staging_disk')) {
            return 'output_left_on_staging';
        }

        $key = $file['record_key'];
        if ($file['asset'] === 'sermon' && $file['field'] === 'video_file_path') {
            $sermon = Sermon::query()->find($file['asset_id']);
            $key = $sermon instanceof Sermon ? $this->outputs->keyForSermonVideo($run, $sermon, (string) $file['path']) : null;
        }

        $record = is_string($key) ? ($run->processing_metadata?->toArray()['media_outputs'][$key] ?? null) : null;
        if (! is_array($record)) {
            return null;
        }

        if ([$record['disk'] ?? null, $record['path'] ?? null] === [$file['disk'], $file['path']]) {
            return null;
        }

        return $this->recordNamesHeldReplacement($file, $record) ? null : 'output_record_disagrees';
    }

    /**
     * A song re-cut and held for review keeps its earlier clip public: the section's record names the
     * held replacement, which the section itself is bound to, not the published song video (961 §825,
     * 976 §958, 2026-12-06).
     *
     * @param  array<string, mixed>  $file
     * @param  array<mixed>  $record
     */
    private function recordNamesHeldReplacement(array $file, array $record): bool
    {
        if ($file['asset'] !== 'song video') {
            return false;
        }

        $section = SongVideo::query()->find((int) $file['asset_id'])?->serviceSection;

        return $section instanceof ServiceSection
            && PublicationCandidate::isUnpublishedReplacement($section)
            && [$record['disk'] ?? null, $record['path'] ?? null] === [$section->extractedAssetDisk(), $section->extracted_video_path];
    }

    private function isInStaging(mixed $path, ?string $batchRoot): bool
    {
        if (! is_string($path) || $path === '' || $batchRoot === null) {
            return false;
        }

        try {
            return Storage::disk((string) config('media-processing.storage.historic_staging_disk'))->exists($batchRoot.'/'.$path);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The staging disk holds a run's files under its batch root, which a worker only sees while
     * scoped to that batch; read from the disk root, live files look missing.
     */
    private function missingFile(string $disk, mixed $path, ?string $batchRoot, string $label): ?string
    {
        if (! is_string($path) || $path === '') {
            return null;
        }

        $located = $disk === config('media-processing.storage.historic_staging_disk') && $batchRoot !== null
            ? $batchRoot.'/'.$path
            : $path;

        try {
            return Storage::disk($disk)->exists($located) ? null : "{$label} ({$disk}:{$located})";
        } catch (Throwable) {
            // An unreachable disk is the probe's stop, not one missing file per row.
            return null;
        }
    }
}
