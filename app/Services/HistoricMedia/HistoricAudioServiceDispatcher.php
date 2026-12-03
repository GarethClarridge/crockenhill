<?php

declare(strict_types=1);

namespace App\Services\HistoricMedia;

use App\Data\HistoricStagingContext;
use App\Enums\ChurchServiceItemSource;
use App\Enums\HistoricImportOperationState;
use App\Enums\ProcessingIntent;
use App\Enums\SermonPublicationState;
use App\Enums\SermonService;
use App\Models\ChurchService;
use App\Models\HistoricImportOperation;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Services\Processing\UnifiedMediaProcessor;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Throwable;

/**
 * Dispatches the 2003–2013 audio-only services from the approved identity
 * bindings (audio-only plan §11.4, §12.1 item 1) under a historic import
 * operation, each as a whole service recorded as sound.
 *
 * The bindings file is the approval: its sha256 must be the operation's plan
 * hash, so only the exact file that was approved can be dispatched, and it is
 * the manifest hash a later export is checked against. Each selected service
 * must be settled, its parts must be the approved bytes, and its sermon rows
 * must exist for that date and service. The run records which sermon it
 * re-cuts (`sermon_binding`), because these occasions can hold two sermon rows
 * and the date-and-service lookup alone would choose between them arbitrarily.
 *
 * This is new tooling beside the retiring video importer, not a widening of it.
 * Delete alongside the other historic import tooling at the historic plan's closeout
 * (IC8), once every audio-only service has been released or ruled out.
 */
final class HistoricAudioServiceDispatcher
{
    /**
     * The ordered two-part services settled 11-18 (plan §7 Q7): part 1 keeps
     * the sermon, part 2 is absorbed. 322/323 plays 323 first. 233/235 is ruled
     * separately in the bindings file (235 survives, 233 is a linked section).
     *
     * @var list<array{int, int}>
     */
    private const SETTLED_JOINS = [
        [38, 39], [40, 41], [48, 49], [57, 58], [66, 67], [93, 94], [128, 129], [130, 131],
        [142, 143], [154, 155], [163, 164], [216, 217], [218, 219], [241, 242], [246, 247], [323, 322],
    ];

    public function __construct(
        private readonly UnifiedMediaProcessor $processor,
        private readonly HistoricStagingGuard $stagingGuard,
        private readonly HistoricStagingContextRegistry $stagingContextRegistry,
        private readonly HistoricProcessingFingerprint $fingerprints,
        private readonly HistoricProcessingThroughput $throughput,
        private readonly HistoricRerunWatch $rerunWatch,
    ) {}

    /**
     * @param  list<string>  $occasionKeys  the services to dispatch this pass, named explicitly
     * @return list<array{occasion_key: string, processing_id: string|null, outcome: string, detail: string|null}>
     *
     * @throws RuntimeException when the bindings, the operation or any selected service is refused;
     *                          nothing is dispatched unless every selected service passes
     */
    public function dispatch(string $bindingsPath, HistoricImportOperation $operation, array $occasionKeys, bool $dryRun = false): array
    {
        if ($occasionKeys === []) {
            throw new RuntimeException('Name the services to dispatch; a pass never defaults to the whole corpus.');
        }

        $bindingsSha256 = is_file($bindingsPath) ? hash_file('sha256', $bindingsPath) : false;

        if (! is_string($bindingsSha256) || ! hash_equals($operation->plan_hash, $bindingsSha256)) {
            throw new RuntimeException('The bindings file is not the one this operation approved (its sha256 must be the operation plan hash).');
        }

        if ($operation->notification_mode !== 'external_disabled') {
            throw new RuntimeException('Historic audio services are dispatched only under an operation that suppresses external notifications.');
        }

        $this->assertOperationAdmitsWork($operation);
        $this->assertWorkersAreNotPaused();

        $bindings = json_decode((string) file_get_contents($bindingsPath), true, flags: JSON_THROW_ON_ERROR);
        $services = [];

        foreach (is_array($bindings['services'] ?? null) ? $bindings['services'] : [] as $service) {
            if (is_array($service) && is_string($service['occasion_key'] ?? null)) {
                $services[$service['occasion_key']] = $service;
            }
        }

        $items = [];

        foreach (array_values(array_unique($occasionKeys)) as $occasionKey) {
            $service = $services[$occasionKey] ?? throw new RuntimeException("Service [{$occasionKey}] is not in the approved bindings.");
            $items[] = $this->approvedItem($service);
        }

        $context = $this->stagingGuard->contextForApprovedPlan($bindingsSha256, $operation->plan_hash);

        if ($dryRun) {
            return array_map(static fn (array $item): array => [
                'occasion_key' => $item['occasion_key'], 'processing_id' => null, 'outcome' => 'would_dispatch', 'detail' => null,
            ], $items);
        }

        return $this->stagingContextRegistry->within(
            $context,
            fn (): array => array_map(fn (array $item): array => $this->dispatchItem($item, $context, $operation), $items),
        );
    }

    /**
     * Only a planned or running operation inside its accepted deadline takes new work (§15.3 item 3). One
     * that is closing, closed or awaiting reconciliation has had its outcome counted, and one past its
     * deadline was approved for a window that has ended; a dry run is refused too, so it never reports
     * work the real dispatch would refuse.
     */
    private function assertOperationAdmitsWork(HistoricImportOperation $operation): void
    {
        if (! in_array($operation->state, [HistoricImportOperationState::Planned, HistoricImportOperationState::Running], true)) {
            throw new RuntimeException("Operation [{$operation->operation_id}] is {$operation->state->value} and not admitting work.");
        }

        if ($operation->accepted_deadline === null || $operation->accepted_deadline->isPast()) {
            throw new RuntimeException("Operation [{$operation->operation_id}] has no live accepted deadline.");
        }
    }

    /**
     * A paused queue is the operator's stop (`round.sh pause`): autotick dispatches nothing while any worker
     * queue is paused, and neither does this. The queues are the watch's own list, the one `pause` and
     * `resume` act on, so a stop and its release are read from the same flags that set them.
     */
    private function assertWorkersAreNotPaused(): void
    {
        $connection = (string) config('queue.default');
        $paused = array_values(array_filter($this->rerunWatch->queues(), static fn (string $queue): bool => Queue::isPaused($connection, $queue)));

        if ($paused !== []) {
            throw new RuntimeException('Worker queues are paused ('.implode(', ', $paused).'); resume the round before dispatching.');
        }
    }

    /**
     * @param  array<string, mixed>  $service
     * @return array{occasion_key: string, date: string, service: SermonService, parts: list<array{part: int, sermon_id: int, local_path: string, sha256: string, bytes: int, duration_seconds: float}>, binding: array{main_sermon_id: int, absorbed_sermon_ids: list<int>, linked_section_sermon_ids: list<int>, rule: string}}
     */
    private function approvedItem(array $service): array
    {
        $occasionKey = (string) $service['occasion_key'];
        $date = is_string($service['date'] ?? null) ? $service['date'] : throw new RuntimeException("Service [{$occasionKey}] has no date.");
        $serviceType = SermonService::tryFrom((string) ($service['service'] ?? ''))
            ?? throw new RuntimeException("Service [{$occasionKey}] names no known service.");

        if (($service['content_type'] ?? null) !== 'sermon') {
            throw new RuntimeException("Service [{$occasionKey}] is not bound to a sermon.");
        }

        $parts = [];

        foreach (is_array($service['parts'] ?? null) ? $service['parts'] : [] as $index => $part) {
            if (! is_array($part) || ($part['part'] ?? null) !== $index + 1 || ! is_int($part['sermon_id'] ?? null)
                || ! is_string($part['local_path'] ?? null) || ! is_string($part['sha256'] ?? null)
                || preg_match('/\A[0-9a-f]{64}\z/', $part['sha256']) !== 1 || ! is_int($part['bytes'] ?? null)
                || ! is_numeric($part['duration_seconds'] ?? null)) {
                throw new RuntimeException("Service [{$occasionKey}] has a malformed part.");
            }

            $parts[] = [
                'part' => $part['part'],
                'sermon_id' => $part['sermon_id'],
                'local_path' => $part['local_path'],
                'sha256' => $part['sha256'],
                'bytes' => $part['bytes'],
                'duration_seconds' => (float) $part['duration_seconds'],
            ];
        }

        if ($parts === []) {
            throw new RuntimeException("Service [{$occasionKey}] has no parts.");
        }

        $binding = $this->settledBinding($occasionKey, $service['identity_binding'] ?? null, $parts);
        $this->assertSourcesAreApproved($occasionKey, $parts);
        $this->assertSermonRows($occasionKey, $date, $serviceType, $binding);

        return [
            'occasion_key' => $occasionKey,
            'date' => $date,
            'service' => $serviceType,
            'parts' => $parts,
            'binding' => $binding,
        ];
    }

    /**
     * A binding is settled when the operator ruled it, when there is only one row to bind, or when
     * it is one of the ordered joins Q7 settled with part 1 surviving. Anything else is refused.
     *
     * @param  list<array{part: int, sermon_id: int, local_path: string, sha256: string, bytes: int, duration_seconds: float}>  $parts
     * @return array{main_sermon_id: int, absorbed_sermon_ids: list<int>, linked_section_sermon_ids: list<int>, rule: string}
     */
    private function settledBinding(string $occasionKey, mixed $binding, array $parts): array
    {
        if (! is_array($binding) || ! is_int($binding['surviving_sermon_id'] ?? null)) {
            throw new RuntimeException("Service [{$occasionKey}] has no identity binding.");
        }

        $partIds = array_column($parts, 'sermon_id');
        $survivor = $binding['surviving_sermon_id'];
        $absorbed = array_values(array_filter((array) ($binding['absorbed_sermon_ids'] ?? []), 'is_int'));
        $linked = array_values(array_filter((array) ($binding['linked_section_sermon_ids'] ?? []), 'is_int'));
        $rule = (string) ($binding['rule'] ?? '');

        $boundIds = [$survivor, ...$absorbed, ...$linked];
        sort($boundIds);
        $sortedPartIds = $partIds;
        sort($sortedPartIds);

        if ($boundIds !== $sortedPartIds) {
            throw new RuntimeException("Service [{$occasionKey}] binding does not account for exactly its parts' sermons.");
        }

        $settled = str_starts_with((string) ($binding['status'] ?? ''), 'settled')
            || (count($parts) === 1 && $absorbed === [] && $linked === [])
            || (in_array($partIds, self::SETTLED_JOINS, true) && $survivor === $partIds[0]
                && $absorbed === array_slice($partIds, 1) && $linked === []);

        if (! $settled) {
            throw new RuntimeException("Service [{$occasionKey}] binding is not settled.");
        }

        return [
            'main_sermon_id' => $survivor,
            'absorbed_sermon_ids' => $absorbed,
            'linked_section_sermon_ids' => $linked,
            'rule' => $rule,
        ];
    }

    /**
     * @param  list<array{part: int, sermon_id: int, local_path: string, sha256: string, bytes: int, duration_seconds: float}>  $parts
     */
    private function assertSourcesAreApproved(string $occasionKey, array $parts): void
    {
        foreach ($parts as $part) {
            $path = $part['local_path'];

            if (! is_file($path) || is_link($path) || filesize($path) !== $part['bytes'] || hash_file('sha256', $path) !== $part['sha256']) {
                throw new RuntimeException("Service [{$occasionKey}] part {$part['part']} is not the approved file.");
            }
        }
    }

    /**
     * @param  array{main_sermon_id: int, absorbed_sermon_ids: list<int>, linked_section_sermon_ids: list<int>, rule: string}  $binding
     */
    private function assertSermonRows(string $occasionKey, string $date, SermonService $service, array $binding): void
    {
        $ids = [$binding['main_sermon_id'], ...$binding['absorbed_sermon_ids'], ...$binding['linked_section_sermon_ids']];
        $rows = Sermon::query()->whereKey($ids)->get()->keyBy('id');

        foreach ($ids as $id) {
            $row = $rows->get($id);

            if (! $row instanceof Sermon || $row->date->toDateString() !== $date || $row->service !== $service) {
                throw new RuntimeException("Service [{$occasionKey}] binds sermon {$id}, which is not a sermon of that date and service here.");
            }

            if ($row->publication_state === SermonPublicationState::Quarantined && $row->historic_import_operation_id !== null) {
                throw new RuntimeException("Service [{$occasionKey}] binds sermon {$id}, which still holds an unreleased historic result; retire the run that produced it first.");
            }
        }
    }

    /**
     * Each bound row exactly as it stands before the run, so retiring the run can put it back
     * ({@see HistoricRunRetirement}). Raw column values: a restore writes them as read, with no casts.
     *
     * @param  array{main_sermon_id: int, absorbed_sermon_ids: list<int>, linked_section_sermon_ids: list<int>, rule: string}  $binding
     * @return list<array{sermon_id: int, attributes: array<string, mixed>}>
     */
    private function boundRowsBeforeRun(array $binding): array
    {
        $ids = array_values(array_unique([$binding['main_sermon_id'], ...$binding['absorbed_sermon_ids'], ...$binding['linked_section_sermon_ids']]));

        return array_map(static function (int $id): array {
            $attributes = (array) DB::table('sermons')->where('id', $id)->first();
            unset($attributes['id'], $attributes['created_at'], $attributes['updated_at']);

            return ['sermon_id' => $id, 'attributes' => $attributes];
        }, $ids);
    }

    /**
     * @param  array{occasion_key: string, date: string, service: SermonService, parts: list<array{part: int, sermon_id: int, local_path: string, sha256: string, bytes: int, duration_seconds: float}>, binding: array{main_sermon_id: int, absorbed_sermon_ids: list<int>, linked_section_sermon_ids: list<int>, rule: string}}  $item
     * @return array{occasion_key: string, processing_id: string|null, outcome: string, detail: string|null}
     */
    private function dispatchItem(array $item, HistoricStagingContext $context, HistoricImportOperation $operation): array
    {
        $jobKey = hash('sha256', "historic-audio-service\0{$context->manifestHash}\0{$item['occasion_key']}");
        $incumbent = collect($item['parts'])->firstWhere('sermon_id', $item['binding']['main_sermon_id']);

        $metadata = [
            'historic_import' => [
                'tag' => 'audio_service',
                'label' => $item['occasion_key'],
                'sources' => array_map(static fn (array $part): array => [
                    'path' => basename($part['local_path']),
                    'size' => $part['bytes'],
                    'mtime' => null,
                    'sha256' => $part['sha256'],
                ], $item['parts']),
                'concatenation' => count($item['parts']) > 1 ? 'sample_join' : 'none',
                'imported_at' => now()->toISOString(),
                'manifest_item_key' => $item['occasion_key'],
                'manifest_hash' => $context->manifestHash,
                'plan_hash' => $context->planHash,
                'staging_context' => $context->toArray(),
                'job_key' => $jobKey,
                'operation_id' => $operation->operation_id,
                'execution_profile' => $this->throughput->executionProfile(),
            ],
            'processing_fingerprint' => $this->fingerprints->forStagingContext($context),
            'sermon_binding' => [
                ...$item['binding'],
                'source' => 'audio_only_identity_bindings',
                'bindings_sha256' => $context->manifestHash,
            ],
            'bound_rows_before_run' => $this->boundRowsBeforeRun($item['binding']),
        ];

        if (is_array($incumbent)) {
            $metadata['incumbent_recording'] = [
                'sermon_id' => $item['binding']['main_sermon_id'],
                // The file the sermon played when these bytes were measured; a later cut changes it (review finding 13).
                'audio_file_path' => Sermon::query()->whereKey($item['binding']['main_sermon_id'])->value('audio_file_path'),
                'sha256' => $incumbent['sha256'],
                'bytes' => $incumbent['bytes'],
                'duration_seconds' => $incumbent['duration_seconds'],
                'basis' => 'manifest_full_decode',
            ];
        }

        $files = array_map(
            static fn (array $part): UploadedFile => new UploadedFile($part['local_path'], basename($part['local_path']), null, null, true),
            $item['parts'],
        );
        $options = ['dedup_key' => $jobKey, 'processing_metadata' => $metadata];
        $date = Carbon::parse($item['date'])->toDateString();

        $churchService = $this->ensureChurchService($date, $item['service']);

        try {
            $result = count($files) > 1
                ? $this->processor->processServiceParts($files, null, $options, $item['service'], $date)
                : $this->processor->process(
                    'audio',
                    $files[0],
                    options: [...$options, 'processing_intent' => ProcessingIntent::WholeService->value],
                    serviceOverride: $item['service'],
                    serviceDateOverride: $date,
                );
        } catch (Throwable $exception) {
            $this->discardUnusedChurchService($churchService);

            throw $exception;
        }

        if (! $result->success) {
            $this->discardUnusedChurchService($churchService);
        }

        return [
            'occasion_key' => $item['occasion_key'],
            'processing_id' => $result->success ? $result->processingId : null,
            'outcome' => $result->success ? 'dispatched' : 'refused',
            'detail' => $result->success ? null : $result->message,
        ];
    }

    /**
     * The occasion's church service, made before its run so that detection starts with the id it will
     * keep. Services before about 2010 have no row, and the projection step used to create one after
     * the ensemble snapshot recorded `church_service_id` as null, which made the banked evidence stale
     * from birth: the run held for review and its question could not be answered.
     *
     * @return array{service: ChurchService, created: bool}
     */
    private function ensureChurchService(string $date, SermonService $service): array
    {
        $churchService = ChurchService::query()->firstOrCreate(
            ['date' => $date, 'service' => $service->value],
            ['source' => ChurchServiceItemSource::Livestream->value, 'needs_review' => false],
        );

        return ['service' => $churchService, 'created' => $churchService->wasRecentlyCreated];
    }

    /**
     * A refused run leaves behind no service this dispatch made, unless something has since linked to it.
     *
     * @param  array{service: ChurchService, created: bool}  $churchService
     */
    private function discardUnusedChurchService(array $churchService): void
    {
        if ($churchService['created'] && ! MediaProcessingLog::query()->where('church_service_id', $churchService['service']->id)->exists()) {
            $churchService['service']->delete();
        }
    }
}
