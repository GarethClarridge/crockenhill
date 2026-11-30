<?php

declare(strict_types=1);

namespace Tests\Integration\Services\HistoricMedia;

use App\Data\ProcessingResult;
use App\Enums\HistoricImportOperationState;
use App\Enums\SermonPublicationState;
use App\Enums\SermonService;
use App\Models\ChurchService;
use App\Models\HistoricImportOperation;
use App\Models\Sermon;
use App\Services\HistoricMedia\HistoricAudioServiceDispatcher;
use App\Services\HistoricMedia\HistoricRerunWatch;
use App\Services\Processing\UnifiedMediaProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class HistoricAudioServiceDispatcherTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    /** @var list<array{string, array<string, mixed>}> */
    private array $calls = [];

    /** @var list<bool> whether the occasion's church service existed when each run was created */
    private array $churchServiceExisted = [];

    protected function setUp(): void
    {
        parent::setUp();

        Config::set([
            'media-processing.storage.historic_staging_disk' => 'historic_staging',
            'media-processing.storage.sermon_disk' => 'historic_staging',
            'media-processing.storage.transcript_disk' => 'historic_staging',
        ]);
        Storage::fake('historic_staging');
        $this->directory = sys_get_temp_dir().'/audio-services-'.uniqid();
        mkdir($this->directory);

        $this->mock(UnifiedMediaProcessor::class, function (MockInterface $processor): void {
            $processor->shouldReceive('process')->andReturnUsing(function (string $type, UploadedFile $file, ?string $date, array $options, ?SermonService $service, ?string $serviceDate): ProcessingResult {
                $this->churchServiceExisted[] = ChurchService::query()->whereDate('date', $serviceDate)->where('service', $service?->value)->exists();
                $this->calls[] = ['single', ['type' => $type, 'files' => [$file->getClientOriginalName()], 'options' => $options, 'service' => $service, 'date' => $serviceDate]];

                return ProcessingResult::success('run-'.count($this->calls), 'ok');
            });
            $processor->shouldReceive('processServiceParts')->andReturnUsing(function (array $files, ?string $date, array $options, ?SermonService $service, ?string $serviceDate): ProcessingResult {
                $this->churchServiceExisted[] = ChurchService::query()->whereDate('date', $serviceDate)->where('service', $service?->value)->exists();
                $this->calls[] = ['parts', ['files' => array_map(static fn (UploadedFile $f): string => $f->getClientOriginalName(), $files), 'options' => $options, 'service' => $service, 'date' => $serviceDate]];

                return ProcessingResult::success('run-'.count($this->calls), 'ok');
            });
        });
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory.'/*') ?: []);
        rmdir($this->directory);
        Mockery::close();

        parent::tearDown();
    }

    #[Test]
    public function a_single_part_service_is_dispatched_as_a_whole_service_bound_to_its_sermon(): void
    {
        $this->sermon(833, '2003-08-30', 'evening');
        [$path, $operation] = $this->bindings([$this->service('2003-08-30-evening', '2003-08-30', 'evening', [833])]);

        $results = app(HistoricAudioServiceDispatcher::class)->dispatch($path, $operation, ['2003-08-30-evening']);

        $this->assertSame('dispatched', $results[0]['outcome']);
        [$kind, $call] = $this->calls[0];
        $this->assertSame('single', $kind);
        $this->assertSame('audio', $call['type']);
        $this->assertSame('whole_service', $call['options']['processing_intent']);
        $this->assertSame(SermonService::Evening, $call['service']);
        $this->assertSame('2003-08-30', $call['date']);

        $metadata = $call['options']['processing_metadata'];
        $this->assertSame(833, $metadata['sermon_binding']['main_sermon_id']);
        $this->assertSame(hash_file('sha256', $path), $metadata['historic_import']['manifest_hash']);
        $this->assertSame($operation->operation_id, $metadata['historic_import']['operation_id']);
        $this->assertSame($call['options']['dedup_key'], $metadata['historic_import']['job_key']);
        $this->assertSame(833, $metadata['incumbent_recording']['sermon_id']);
        $this->assertSame(hash_file('sha256', $this->directory.'/833.mp3'), $metadata['incumbent_recording']['sha256']);
        $this->assertSame(Sermon::query()->whereKey(833)->value('audio_file_path'), $metadata['incumbent_recording']['audio_file_path'], 'the file the sermon played when its bytes were measured');
        $this->assertSame(hash_file('sha256', $path), $metadata['historic_import']['staging_context']['manifest_hash']);
    }

    #[Test]
    public function a_settled_join_is_dispatched_as_its_parts_in_order_with_part_two_absorbed(): void
    {
        $this->sermon(323, '2007-01-07', 'morning');
        $this->sermon(322, '2007-01-07', 'morning');
        [$path, $operation] = $this->bindings([$this->service('2007-01-07-morning', '2007-01-07', 'morning', [323, 322], absorbed: [322])]);

        app(HistoricAudioServiceDispatcher::class)->dispatch($path, $operation, ['2007-01-07-morning']);

        [$kind, $call] = $this->calls[0];
        $this->assertSame('parts', $kind);
        $this->assertSame(['323.mp3', '322.mp3'], $call['files']);
        $this->assertSame(323, $call['options']['processing_metadata']['sermon_binding']['main_sermon_id']);
        $this->assertSame([322], $call['options']['processing_metadata']['sermon_binding']['absorbed_sermon_ids']);
        $this->assertSame('sample_join', $call['options']['processing_metadata']['historic_import']['concatenation']);
    }

    #[Test]
    public function an_operator_ruling_binds_the_second_part_as_the_sermon_and_links_the_first_as_a_section(): void
    {
        $this->sermon(233, '2005-11-20', 'evening');
        $this->sermon(235, '2005-11-20', 'evening');
        [$path, $operation] = $this->bindings([$this->service('2005-11-20-evening', '2005-11-20', 'evening', [233, 235], survivor: 235, linked: [233], status: 'settled_by_operator')]);

        app(HistoricAudioServiceDispatcher::class)->dispatch($path, $operation, ['2005-11-20-evening']);

        $binding = $this->calls[0][1]['options']['processing_metadata']['sermon_binding'];
        $this->assertSame(235, $binding['main_sermon_id']);
        $this->assertSame([233], $binding['linked_section_sermon_ids']);
        $this->assertSame(235, $this->calls[0][1]['options']['processing_metadata']['incumbent_recording']['sermon_id']);
    }

    #[Test]
    public function the_occasions_church_service_exists_before_the_run_is_created(): void
    {
        $this->sermon(493, '2009-01-25', 'evening');
        $this->sermon(142, '2004-12-19', 'evening');
        $this->sermon(143, '2004-12-19', 'evening');
        [$path, $operation] = $this->bindings([
            $this->service('2009-01-25-evening', '2009-01-25', 'evening', [493]),
            $this->service('2004-12-19-evening', '2004-12-19', 'evening', [142, 143], absorbed: [143]),
        ]);

        app(HistoricAudioServiceDispatcher::class)->dispatch($path, $operation, ['2009-01-25-evening', '2004-12-19-evening']);

        $this->assertSame([true, true], $this->churchServiceExisted);
        $this->assertSame(1, ChurchService::query()->whereDate('date', '2009-01-25')->where('service', 'evening')->count());
    }

    #[Test]
    public function an_existing_church_service_is_reused_untouched(): void
    {
        $this->sermon(833, '2003-08-30', 'evening');
        $existing = ChurchService::factory()->create(['date' => '2003-08-30', 'service' => 'evening']);
        $before = $existing->fresh()->getAttributes();
        [$path, $operation] = $this->bindings([$this->service('2003-08-30-evening', '2003-08-30', 'evening', [833])]);

        app(HistoricAudioServiceDispatcher::class)->dispatch($path, $operation, ['2003-08-30-evening']);

        $this->assertSame(1, ChurchService::query()->count());
        $this->assertSame($before, $existing->fresh()->getAttributes());
    }

    #[Test]
    public function a_dry_run_creates_no_church_service(): void
    {
        $this->sermon(493, '2009-01-25', 'evening');
        [$path, $operation] = $this->bindings([$this->service('2009-01-25-evening', '2009-01-25', 'evening', [493])]);

        app(HistoricAudioServiceDispatcher::class)->dispatch($path, $operation, ['2009-01-25-evening'], dryRun: true);

        $this->assertSame(0, ChurchService::query()->count());
    }

    #[Test]
    public function a_refused_run_leaves_no_church_service_that_the_dispatch_created(): void
    {
        $this->mock(UnifiedMediaProcessor::class, function (MockInterface $processor): void {
            $processor->shouldReceive('process')->andReturn(ProcessingResult::failure('run-refused', 'refused', 'refused'));
        });
        $this->sermon(493, '2009-01-25', 'evening');
        [$path, $operation] = $this->bindings([$this->service('2009-01-25-evening', '2009-01-25', 'evening', [493])]);

        $results = app(HistoricAudioServiceDispatcher::class)->dispatch($path, $operation, ['2009-01-25-evening']);

        $this->assertSame('refused', $results[0]['outcome']);
        $this->assertSame(0, ChurchService::query()->count());
    }

    /**
     * Retirement puts a bound row back exactly as it stood before the run, so the run has to record
     * that state before anything can change it (stage C part 3, 11-29: retire-run deleted the row).
     */
    #[Test]
    public function every_bound_row_is_recorded_as_it_stood_before_the_run(): void
    {
        $this->sermon(235, '2005-11-20', 'evening');
        $this->sermon(233, '2005-11-20', 'evening');
        [$path, $operation] = $this->bindings([$this->service('2005-11-20-evening', '2005-11-20', 'evening', [233, 235], survivor: 235, linked: [233], status: 'settled_by_operator')]);

        app(HistoricAudioServiceDispatcher::class)->dispatch($path, $operation, ['2005-11-20-evening']);

        $recorded = $this->calls[0][1]['options']['processing_metadata']['bound_rows_before_run'];

        $this->assertSame([235, 233], array_column($recorded, 'sermon_id'));

        foreach ($recorded as $row) {
            $attributes = (array) DB::table('sermons')->where('id', $row['sermon_id'])->first();
            unset($attributes['id'], $attributes['created_at'], $attributes['updated_at']);

            $this->assertSame($attributes, $row['attributes']);
        }
    }

    /**
     * A bound row still holding an earlier run's unreleased cut is not the incumbent: measuring it
     * would compare the new cut with the old run's (the six "could not be measured" holds, 11-29).
     */
    #[Test]
    public function a_bound_row_still_holding_an_unreleased_historic_result_is_refused(): void
    {
        $this->sermon(514, '2009-04-26', 'morning');
        [$path, $operation] = $this->bindings([$this->service('2009-04-26-morning', '2009-04-26', 'morning', [514])]);
        Sermon::query()->whereKey(514)->update([
            'publication_state' => SermonPublicationState::Quarantined->value,
            'asset_disk' => 'historic_quarantine',
            'historic_import_operation_id' => $operation->id,
        ]);

        $this->expectRefusal(fn () => app(HistoricAudioServiceDispatcher::class)->dispatch($path, $operation, ['2009-04-26-morning']), 'retire the run that produced it');
        $this->assertSame([], $this->calls);
    }

    #[Test]
    public function a_join_nobody_settled_is_refused(): void
    {
        $this->sermon(500, '2008-03-02', 'morning');
        $this->sermon(501, '2008-03-02', 'morning');
        [$path, $operation] = $this->bindings([$this->service('2008-03-02-morning', '2008-03-02', 'morning', [500, 501], absorbed: [501])]);

        $this->expectRefusal(fn () => app(HistoricAudioServiceDispatcher::class)->dispatch($path, $operation, ['2008-03-02-morning']), 'not settled');
    }

    #[Test]
    public function a_settled_join_with_its_survivor_swapped_is_refused(): void
    {
        $this->sermon(38, '2003-09-21', 'morning');
        $this->sermon(39, '2003-09-21', 'morning');
        [$path, $operation] = $this->bindings([$this->service('2003-09-21-morning', '2003-09-21', 'morning', [38, 39], survivor: 39, absorbed: [38])]);

        $this->expectRefusal(fn () => app(HistoricAudioServiceDispatcher::class)->dispatch($path, $operation, ['2003-09-21-morning']), 'not settled');
    }

    #[Test]
    public function bindings_other_than_the_approved_file_are_refused(): void
    {
        $this->sermon(833, '2003-08-30', 'evening');
        [$path, $operation] = $this->bindings([$this->service('2003-08-30-evening', '2003-08-30', 'evening', [833])]);
        file_put_contents($path, file_get_contents($path)."\n");

        $this->expectRefusal(fn () => app(HistoricAudioServiceDispatcher::class)->dispatch($path, $operation, ['2003-08-30-evening']), 'not the one this operation approved');
    }

    #[Test]
    public function a_changed_source_file_or_a_sermon_of_another_date_is_refused_and_nothing_is_dispatched(): void
    {
        $this->sermon(833, '2003-08-30', 'evening');
        $this->sermon(834, '2003-08-31', 'evening');
        [$path, $operation] = $this->bindings([
            $this->service('2003-08-30-evening', '2003-08-30', 'evening', [833]),
            $this->service('2003-08-24-evening', '2003-08-24', 'evening', [834]),
        ]);

        $this->expectRefusal(fn () => app(HistoricAudioServiceDispatcher::class)->dispatch($path, $operation, ['2003-08-30-evening', '2003-08-24-evening']), 'not a sermon of that date and service');
        $this->assertSame([], $this->calls);

        file_put_contents($this->directory.'/833.mp3', 'changed');
        $this->expectRefusal(fn () => app(HistoricAudioServiceDispatcher::class)->dispatch($path, $operation, ['2003-08-30-evening']), 'not the approved file');
        $this->assertSame([], $this->calls);
    }

    #[Test]
    public function a_service_outside_the_bindings_or_an_empty_selection_is_refused_and_a_dry_run_dispatches_nothing(): void
    {
        $this->sermon(833, '2003-08-30', 'evening');
        [$path, $operation] = $this->bindings([$this->service('2003-08-30-evening', '2003-08-30', 'evening', [833])]);
        $dispatcher = app(HistoricAudioServiceDispatcher::class);

        $this->expectRefusal(fn () => $dispatcher->dispatch($path, $operation, ['2003-08-31-morning']), 'not in the approved bindings');
        $this->expectRefusal(fn () => $dispatcher->dispatch($path, $operation, []), 'never defaults');

        $this->assertSame('would_dispatch', $dispatcher->dispatch($path, $operation, ['2003-08-30-evening'], dryRun: true)[0]['outcome']);
        $this->assertSame([], $this->calls);
    }

    /**
     * §15.3 item 3: admission checked the plan hash and notification mode, but dispatched under an operation
     * that was closing, closed, awaiting reconciliation or past its accepted deadline.
     *
     * @return array<string, array{HistoricImportOperationState, string|null, string}>
     */
    public static function operationsNotAdmittingWork(): array
    {
        return [
            'closeout required' => [HistoricImportOperationState::CloseoutRequired, '+1 day', 'not admitting work'],
            'round closeout required' => [HistoricImportOperationState::RoundCloseoutRequired, '+1 day', 'not admitting work'],
            'complete' => [HistoricImportOperationState::Complete, '+1 day', 'not admitting work'],
            'reconciliation required' => [HistoricImportOperationState::ReconciliationRequired, '+1 day', 'not admitting work'],
            'deadline passed' => [HistoricImportOperationState::Planned, '-1 minute', 'accepted deadline'],
            'no deadline' => [HistoricImportOperationState::Planned, null, 'accepted deadline'],
        ];
    }

    #[Test]
    #[DataProvider('operationsNotAdmittingWork')]
    public function an_operation_not_admitting_work_dispatches_nothing_even_in_a_dry_run(HistoricImportOperationState $state, ?string $deadline, string $message): void
    {
        $this->sermon(833, '2003-08-30', 'evening');
        [$path, $operation] = $this->bindings([$this->service('2003-08-30-evening', '2003-08-30', 'evening', [833])]);
        HistoricImportOperation::query()->whereKey($operation->id)->update([
            'accepted_deadline' => $deadline === null ? null : now()->modify($deadline),
            'state' => $state->value,
        ]);
        $operation->refresh();
        $dispatcher = app(HistoricAudioServiceDispatcher::class);

        $this->expectRefusal(fn () => $dispatcher->dispatch($path, $operation, ['2003-08-30-evening']), $message);
        $this->expectRefusal(fn () => $dispatcher->dispatch($path, $operation, ['2003-08-30-evening'], dryRun: true), $message);
        $this->assertSame([], $this->calls);
        $this->assertSame(0, ChurchService::query()->count());
    }

    /**
     * §15.3 item 3, pause and resume: `round.sh pause` pauses every worker queue and autotick then dispatches
     * nothing, but this dispatch never looked, so a pass could be queued behind an operator's stop.
     */
    #[Test]
    public function a_paused_round_dispatches_nothing_until_it_is_resumed(): void
    {
        $this->sermon(833, '2003-08-30', 'evening');
        [$path, $operation] = $this->bindings([$this->service('2003-08-30-evening', '2003-08-30', 'evening', [833])]);
        $dispatcher = app(HistoricAudioServiceDispatcher::class);
        $connection = (string) config('queue.default');
        $queues = app(HistoricRerunWatch::class)->queues();
        $this->assertNotEmpty($queues);

        Queue::pause($connection, $queues[array_key_last($queues)]);

        $this->expectRefusal(fn () => $dispatcher->dispatch($path, $operation, ['2003-08-30-evening']), 'paused');
        $this->expectRefusal(fn () => $dispatcher->dispatch($path, $operation, ['2003-08-30-evening'], dryRun: true), 'paused');
        $this->assertSame([], $this->calls);
        $this->assertSame(0, ChurchService::query()->count());

        Queue::resume($connection, $queues[array_key_last($queues)]);

        $this->assertSame('dispatched', $dispatcher->dispatch($path, $operation, ['2003-08-30-evening'])[0]['outcome']);
    }

    #[Test]
    public function a_running_operation_within_its_deadline_still_dispatches(): void
    {
        $this->sermon(833, '2003-08-30', 'evening');
        [$path, $operation] = $this->bindings([$this->service('2003-08-30-evening', '2003-08-30', 'evening', [833])]);
        $operation->transitionTo(HistoricImportOperationState::Running);

        $results = app(HistoricAudioServiceDispatcher::class)->dispatch($path, $operation, ['2003-08-30-evening']);

        $this->assertSame('dispatched', $results[0]['outcome']);
    }

    #[Test]
    public function the_command_reports_a_dry_run_and_fails_on_a_missing_operation_or_a_refusal(): void
    {
        $this->sermon(833, '2003-08-30', 'evening');
        [$path, $operation] = $this->bindings([$this->service('2003-08-30-evening', '2003-08-30', 'evening', [833])]);

        $this->artisan('historic-import:dispatch-audio-services', ['bindings' => $path, '--operation' => $operation->operation_id, '--occasion' => ['2003-08-30-evening'], '--dry-run' => true])
            ->expectsOutputToContain('would_dispatch')
            ->assertSuccessful();
        $this->artisan('historic-import:dispatch-audio-services', ['bindings' => $path, '--operation' => 'no-such-operation', '--occasion' => ['2003-08-30-evening']])
            ->assertFailed();
        $this->artisan('historic-import:dispatch-audio-services', ['bindings' => $path, '--operation' => $operation->operation_id, '--occasion' => ['2009-01-01-morning']])
            ->expectsOutputToContain('not in the approved bindings')
            ->assertFailed();
        $this->assertSame([], $this->calls);
    }

    private function expectRefusal(callable $dispatch, string $message): void
    {
        try {
            $dispatch();
            $this->fail('The dispatch was not refused.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    private function sermon(int $id, string $date, string $service): void
    {
        Sermon::factory()->create(['id' => $id, 'date' => $date, 'service' => $service]);
        file_put_contents($this->directory."/{$id}.mp3", "audio of sermon {$id}");
    }

    /**
     * @param  list<int>  $sermonIds  in playing order
     * @param  list<int>  $absorbed
     * @param  list<int>  $linked
     * @return array<string, mixed>
     */
    private function service(string $key, string $date, string $service, array $sermonIds, ?int $survivor = null, array $absorbed = [], array $linked = [], string $status = 'proposal_only'): array
    {
        $parts = [];

        foreach ($sermonIds as $index => $id) {
            $file = $this->directory."/{$id}.mp3";
            $parts[] = [
                'part' => $index + 1,
                'sermon_id' => $id,
                'local_path' => $file,
                'sha256' => hash_file('sha256', $file),
                'bytes' => filesize($file),
                'duration_seconds' => 1800.5 + $index,
                'start_offset_seconds' => 0.0,
            ];
        }

        return [
            'occasion_key' => $key,
            'date' => $date,
            'service' => $service,
            'content_type' => 'sermon',
            'parts' => $parts,
            'identity_binding' => [
                'surviving_sermon_id' => $survivor ?? $sermonIds[0],
                'absorbed_sermon_ids' => $absorbed,
                'linked_section_sermon_ids' => $linked,
                'status' => $status,
                'rule' => $status === 'proposal_only' ? 'part_1_row' : 'operator_ruling',
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $services
     * @return array{string, HistoricImportOperation}
     */
    private function bindings(array $services): array
    {
        $path = $this->directory.'/identity-bindings.json';
        file_put_contents($path, json_encode(['status' => 'proposals_not_dispatch_authorisation', 'services' => $services], JSON_THROW_ON_ERROR));

        $operation = HistoricImportOperation::query()->create([
            'operation_id' => 'audio-services-test',
            'binding_hash' => str_repeat('a', 64),
            'batch_key' => 'audio-services-test',
            'manifest_hashes' => ['audio_services' => hash_file('sha256', $path)],
            'plan_hash' => hash_file('sha256', $path),
            'target_fingerprint' => str_repeat('d', 64),
            'runtime_fingerprint' => str_repeat('e', 64),
            'notification_mode' => 'external_disabled',
            'state' => HistoricImportOperationState::Planned,
            'accepted_deadline' => now()->addDay(),
        ]);

        return [$path, $operation];
    }
}
