<?php

declare(strict_types=1);

namespace Tests\Integration\Services\HistoricMedia;

use App\Enums\SermonPublicationState;
use App\Enums\SermonReferenceProvenance;
use App\Enums\SermonTitleProvenance;
use App\Exceptions\SeedResidueException;
use App\Livewire\Admin\Sermons\EditSermon;
use App\Models\HistoricImportOperation;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\ScripturePassage;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\User;
use App\Services\HistoricMedia\HistoricProcessingResultBundle;
use App\Services\HistoricMedia\HistoricProcessingResultBundleImporter;
use App\Services\HistoricMedia\HistoricProcessingResultInventory;
use App\Services\HistoricMedia\ProductionSermonBinding;
use App\Services\Import\ProductionCensusExporter;
use App\Support\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Concerns\NumbersSermonsPastHeldOnes;
use Tests\TestCase;

class ProductionSermonBindingTest extends TestCase
{
    use NumbersSermonsPastHeldOnes;
    use RefreshDatabase;

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = storage_path('scratch/reference-correction-20261115-wp51/test-'.bin2hex(random_bytes(8)));
        mkdir($this->folder, 0700, true);
        Storage::fake('binding_old', ['root' => $this->folder.'/old']);
        Storage::fake('historic_staging', ['root' => $this->folder.'/staging']);
        Storage::fake('historic_quarantine', ['root' => $this->folder.'/quarantine']);
        config([
            'media-processing.storage.sermon_disk' => 'binding_old',
            'media-processing.storage.transcript_disk' => 'binding_old',
            'thumbnail-generation.storage.disk' => 'binding_old',
            'media-processing.storage.historic_staging_disk' => 'historic_staging',
            'media-processing.storage.historic_quarantine_disk' => 'historic_quarantine',
        ]);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function an_explicit_reference_correction_rebuilds_passage_and_filters(bool $cached): void
    {
        $old = ScripturePassage::factory()->create(['normalized_reference' => '3 John 1:10-11']);
        $correct = $cached ? ScripturePassage::factory()->create(['normalized_reference' => '2 John 1:10-11']) : null;
        [$target, $bundle] = $this->fixture(null, ['reference' => '3 John 1:10-11', 'scripture_passage_id' => $old->id]);
        $bound = $this->bind($bundle, $target->id, ['reference' => '2 John 1:10-11']);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);
        $target->refresh();
        $this->assertSame('2 John 1:10-11', $target->reference);
        $this->assertSame('curated', $target->reference_provenance?->value);
        $this->assertSame($correct?->id, $target->scripture_passage_id);
        $this->assertSame(['2 John'], $target->scriptureFilters()->pluck('bible_book')->all());
        $this->assertSame([1], $target->scriptureFilters()->pluck('bible_chapter')->all());
        $this->assertSame('2 John 1:10-11', $target->media_replacement_history[0]['corrections_applied']['reference']['applied']);
        $this->assertSame('already_present', $importer->prepareService($bound)->classification);
    }

    #[Test]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    #[TestWith([false, false])]
    public function bound_partial_recording_is_the_union_of_production_and_local(bool $production, bool $local): void
    {
        [$target, $bundle] = $this->fixture(null, ['partial_recording' => $production]);
        $bundle['services'][0]['media_graph']['publications'][0]['partial_recording'] = $local;
        $bundle['services'][0]['media_graph']['logical_hash'] = app(HistoricProcessingResultInventory::class)->logicalHash($bundle['services'][0]['media_graph']);
        $bound = $this->bind($this->rehash($bundle), $target->id);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);
        $this->assertSame($production || $local, $target->fresh()->partial_recording);
        $this->assertSame('already_present', $importer->prepareService($bound)->classification);
    }

    /**
     * Review finding 15 (2026-11-23): the import kept production's flag as a union but replaced its `manual`
     * provenance with staging metadata, so an operator's decision either way could be undone: a cleared flag was set
     * again, and a later complete assessment could clear a flag the operator set.
     */
    #[Test]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    public function an_operators_partial_recording_decision_survives_a_bound_import(bool $production, bool $local): void
    {
        [$target, $bundle] = $this->fixture(null, ['partial_recording' => $production, 'recording_metadata' => [
            'partial_recording_source' => 'manual', 'partial_recording_set_by_user_id' => 7, 'partial_recording_set_at' => '2026-11-01T10:00:00+00:00',
        ]]);
        $publication = &$bundle['services'][0]['media_graph']['publications'][0];
        $publication['partial_recording'] = $local;
        $publication['recording_metadata'] = ['tail' => 'speech', 'decision' => 'partial', 'partial_recording_source' => $local ? 'pipeline' : null];
        unset($publication);
        $bundle['services'][0]['media_graph']['logical_hash'] = app(HistoricProcessingResultInventory::class)->logicalHash($bundle['services'][0]['media_graph']);
        $bound = $this->bind($this->rehash($bundle), $target->id);
        $importer = app(HistoricProcessingResultBundleImporter::class);

        $importer->importService($bound, $importer->prepareService($bound)->planHash);

        $target->refresh();
        $this->assertSame($production, $target->partial_recording, 'the operator\'s decision stands, either way');
        $this->assertSame('manual', $target->recording_metadata['partial_recording_source'] ?? null);
        $this->assertSame(7, $target->recording_metadata['partial_recording_set_by_user_id'] ?? null);
        $this->assertSame('speech', $target->recording_metadata['tail'] ?? null, 'the run\'s own assessment is still recorded');
        $this->assertSame('already_present', $importer->prepareService($bound)->classification);
    }

    #[Test]
    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['nonsense'])]
    #[TestWith(['2 John 2:10-11'])]
    #[TestWith(['John 3:999'])]
    #[TestWith([123])]
    public function malformed_reference_corrections_are_refused(mixed $reference): void
    {
        [$target, $bundle] = $this->fixture();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('correction');
        $this->bind($bundle, $target->id, ['reference' => $reference]);
    }

    #[Test]
    public function a_reference_correction_is_hash_bound(): void
    {
        [$target, $bundle] = $this->fixture();
        $bound = $this->bind($bundle, $target->id, ['reference' => '2 John 1:10-11']);
        $bound['production_binding']['entries'][0]['corrections']['reference'] = '3 John 1:10-11';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('binding hash');
        app(HistoricProcessingResultBundle::class)->validate($this->rehash($bound));
    }

    #[Test]
    public function a_reference_correction_does_not_bypass_the_seed_signature(): void
    {
        [$target, $bundle] = $this->fixture();
        $bundle['services'][0]['date'] = '2024-12-15';
        $publication = &$bundle['services'][0]['media_graph']['publications'][0];
        $publication['date'] = '2024-12-15';
        $publication['title'] = 'The Birth of Our Saviour';
        unset($publication);
        $bundle['services'][0]['media_graph']['logical_hash'] = app(HistoricProcessingResultInventory::class)->logicalHash($bundle['services'][0]['media_graph']);
        $this->expectException(SeedResidueException::class);
        $this->expectExceptionMessage('seeded');
        $this->bind($this->rehash($bundle), $target->id, ['reference' => '2 John 1:10-11']);
    }

    #[Test]
    public function a_cleared_partial_flag_is_detected_on_replay(): void
    {
        [$target, $bundle] = $this->fixture(null, ['partial_recording' => true]);
        $bound = $this->bind($bundle, $target->id);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);
        $target->refresh()->forceFill(['partial_recording' => false])->saveQuietly();
        $this->assertNotSame('already_present', $importer->prepareService($bound)->classification);
    }

    #[Test]
    public function binding_replaces_in_place_retains_old_bytes_and_reruns_without_changes(): void
    {
        [$target, $bundle] = $this->fixture();
        $bound = $this->bind($bundle, $target->id);
        Bus::fake();
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $plan = $importer->prepareService($bound);
        $result = $importer->importService($bound, $plan->planHash);
        $target->refresh();

        $this->assertDatabaseCount('sermons', 1);
        $this->assertSame($target->id, $result['processing_log']->sermon_id);
        $this->assertSame('production-public-address', $target->slug);
        $this->assertNotSame('Approved local title', $target->title);
        $this->assertSame('curated', $target->title_provenance->value);
        $this->assertSame(SermonPublicationState::Quarantined, $target->publication_state);
        $this->assertSame('historic_quarantine', $target->asset_disk);
        $this->assertStringContainsString('production-bindings/'.$bound['production_binding']['binding_hash'].'/', $target->audio_file_path);
        $this->assertSame('approved audio', Storage::disk('historic_quarantine')->get($target->audio_file_path));
        $this->assertSame('old audio', Storage::disk('binding_old')->get('old.mp3'));
        $this->assertSame('old video', Storage::disk('binding_old')->get('old.mp4'));
        $history = $target->getAttribute('media_replacement_history');
        $this->assertCount(1, $history);
        $this->assertSame('old.mp3', $history[0]['previous_row']['audio_file_path']);
        $this->assertSame('old.mp4', $history[0]['previous_row']['video_file_path']);
        $this->assertSame(hash_file('sha256', $this->folder.'/census.jsonl'), $history[0]['census_sha256']);
        $this->assertSame(hash('sha256', 'old audio'), $history[0]['previous_assets']['audio_file_path']['sha256']);
        $this->assertSame('Romans', $history[0]['previous_scripture_filters'][0]['bible_book']);

        $secondPlan = $importer->prepareService($bound);
        $this->assertSame('already_present', $secondPlan->classification, $secondPlan->reason);
        $second = $importer->importService($bound, $secondPlan->planHash);
        $this->assertSame([], $second['created_assets']);
        $this->assertSame($history, $target->fresh()->getAttribute('media_replacement_history'));
        Bus::assertNothingDispatched();
    }

    /**
     * Found by the release rehearsal (11-25): the census wrote a whole-second duration (`1500.0`) as `1500`,
     * which re-read as an integer, so its hash never matched the live row and the import refused a target
     * that had not changed. 810 of the 1,259 local sermons with a duration are whole seconds.
     */
    #[Test]
    public function a_target_whose_duration_is_a_whole_second_imports(): void
    {
        [$target, $bundle] = $this->fixture(null, ['duration' => 1500.0, 'segment_start_time' => 120.0]);
        $bound = $this->bind($bundle, $target->id);
        Bus::fake();
        $importer = app(HistoricProcessingResultBundleImporter::class);

        $result = $importer->importService($bound, $importer->prepareService($bound)->planHash);

        $this->assertSame($target->id, $result['processing_log']->sermon_id);
    }

    #[Test]
    #[TestWith(['slug'])]
    #[TestWith(['audio_file_path'])]
    #[TestWith(['summary'])]
    public function a_changed_production_row_is_rejected_before_any_apply_write(string $field): void
    {
        [$target, $bundle] = $this->fixture();
        $bound = $this->bind($bundle, $target->id);
        $target->forceFill([$field => 'changed'])->saveQuietly();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('census');
        try {
            app(HistoricProcessingResultBundleImporter::class)->prepareService($bound);
        } finally {
            $this->assertDatabaseCount('media_processing_logs', 0);
            $this->assertSame([], Storage::disk('historic_quarantine')->allFiles());
        }
    }

    #[Test]
    public function changed_old_bytes_are_rejected_even_if_the_row_is_unchanged(): void
    {
        [$target, $bundle] = $this->fixture();
        $bound = $this->bind($bundle, $target->id);
        Storage::disk('binding_old')->put('old.mp3', 'bad audio');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('census');
        app(HistoricProcessingResultBundleImporter::class)->prepareService($bound);
    }

    #[Test]
    public function apply_rechecks_the_target_after_preparation(): void
    {
        [$target, $bundle] = $this->fixture();
        $bound = $this->bind($bundle, $target->id);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $plan = $importer->prepareService($bound);
        $target->forceFill(['summary' => 'changed after prepare'])->saveQuietly();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('census');
        try {
            DB::transaction(fn () => $importer->persistPreparedService($plan, $plan->planHash));
        } finally {
            $this->assertDatabaseCount('media_processing_logs', 0);
        }
    }

    #[Test]
    #[TestWith([718])]
    #[TestWith([720])]
    #[TestWith([726])]
    public function held_back_ids_are_never_bound(int $id): void
    {
        [, $bundle] = $this->fixture($id);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('held');
        $this->bind($bundle, $id);
    }

    #[Test]
    #[TestWith(['unmapped'])]
    #[TestWith(['duplicate_run'])]
    #[TestWith(['duplicate_target'])]
    #[TestWith(['unknown_run'])]
    #[TestWith(['unknown_target'])]
    #[TestWith(['wrong_service'])]
    #[TestWith(['tampered_census'])]
    #[TestWith(['truncated_census'])]
    #[TestWith(['missing_publication_asset'])]
    #[TestWith(['publication_slug_collision'])]
    public function generation_refuses_ambiguous_or_mismatched_evidence(string $case): void
    {
        [$target, $bundle] = $this->fixture();
        $mapping = [['processing_key' => 'approved-run', 'target_sermon_id' => $target->id]];
        if ($case === 'unmapped') {
            $mapping = [];
        } elseif ($case === 'duplicate_run' || $case === 'duplicate_target') {
            $mapping[] = $mapping[0];
            if ($case === 'duplicate_target') {
                $mapping[1]['processing_key'] = 'another-run';
            }
        } elseif ($case === 'unknown_run') {
            $mapping[0]['processing_key'] = 'unknown';
        } elseif ($case === 'unknown_target') {
            $mapping[0]['target_sermon_id'] = 999999;
        } elseif ($case === 'wrong_service') {
            $bundle['services'][0]['date'] = '2026-08-03';
            $bundle = $this->rehash($bundle);
        } elseif ($case === 'tampered_census') {
            file_put_contents($this->folder.'/census.jsonl', str_replace('old.mp3', 'bad.mp3', file_get_contents($this->folder.'/census.jsonl')));
        } elseif ($case === 'missing_publication_asset') {
            $bundle['services'][0]['assets'][0]['roles'] = ['run_audio_file_path'];
            $bundle = $this->rehash($bundle);
        } elseif ($case === 'publication_slug_collision') {
            $publication = $bundle['services'][0]['media_graph']['publications'][0];
            $publication['section_key'] = 'another-publication';
            $publication['publication_key'] = 'another-publication';
            $publication['slug'] = $target->slug;
            $bundle['services'][0]['media_graph']['publications'][] = $publication;
            $bundle['services'][0]['media_graph']['logical_hash'] = app(HistoricProcessingResultInventory::class)->logicalHash($bundle['services'][0]['media_graph']);
            $bundle = $this->rehash($bundle);
        } else {
            $lines = file($this->folder.'/census.jsonl');
            array_pop($lines);
            file_put_contents($this->folder.'/census.jsonl', implode('', $lines));
        }
        $this->expectException(RuntimeException::class);
        app(ProductionSermonBinding::class)->bind($bundle, $this->folder.'/census.jsonl', $mapping);
    }

    #[Test]
    public function binding_and_bundle_hashes_protect_the_mapping_and_run_graph(): void
    {
        [$target, $bundle] = $this->fixture();
        $bound = $this->bind($bundle, $target->id);
        $bound['production_binding']['entries'][0]['target_sermon_id'] = 123456;
        $bound = $this->rehash($bound);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('binding');
        app(HistoricProcessingResultBundle::class)->validate($bound);
    }

    #[Test]
    public function an_explicit_create_cannot_fall_back_to_enriching_an_existing_sermon(): void
    {
        [$target, $bundle] = $this->fixture();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unmapped census sermon');
        $this->bind($bundle, null);
    }

    #[Test]
    public function the_file_only_command_writes_a_valid_private_bundle_and_refuses_overwrite(): void
    {
        [$target, $bundle] = $this->fixture();
        file_put_contents($this->folder.'/bundle.json', CanonicalJson::encodeReadable($bundle));
        file_put_contents($this->folder.'/mapping.json', CanonicalJson::encodeReadable([
            ['processing_key' => 'approved-run', 'target_sermon_id' => $target->id],
        ]));
        $options = ['--bundle' => $this->folder.'/bundle.json', '--census' => $this->folder.'/census.jsonl',
            '--mapping' => $this->folder.'/mapping.json', '--output' => $this->folder.'/bound.json'];
        Bus::fake();
        $before = $target->fresh()->getRawOriginal();
        $this->artisan('historic-import:bind-production-sermons', $options)->assertSuccessful();
        $contents = file_get_contents($this->folder.'/bound.json');
        $bound = app(HistoricProcessingResultBundle::class)->decode($contents);
        $this->assertSame($target->id, $bound['production_binding']['entries'][0]['target_sermon_id']);
        $this->assertSame(0600, fileperms($this->folder.'/bound.json') & 0777);
        $this->artisan('historic-import:bind-production-sermons', $options)->assertFailed();
        $this->assertSame($contents, file_get_contents($this->folder.'/bound.json'));
        $this->assertSame($before, $target->fresh()->getRawOriginal());
        $this->assertDatabaseCount('media_processing_logs', 0);
        $this->assertSame([], Storage::disk('historic_quarantine')->allFiles());
        Bus::assertNothingDispatched();
    }

    /** 978 (#1505): its song clip is all a service with no sermon has, and a song is not a publication. */
    #[Test]
    public function a_service_that_held_no_sermon_binds_with_songs_alone(): void
    {
        app(ProductionCensusExporter::class)->export($this->folder.'/census.jsonl', false);

        $bound = $this->bind($this->sermonlessBundle(['sections' => [], 'sermon_absence' => ['occasion' => 'carol_service', 'explanation' => 'Carols.']]), null);

        $this->assertNull($bound['production_binding']['entries'][0]['target_sermon_id']);

        $this->expectExceptionMessage('Production binding requires one main publication');
        $this->bind($this->sermonlessBundle(['sections' => []]), null);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function mistypedCorrections(): iterable
    {
        yield 'a field name' => [['corrections' => ['title' => 'Agreed title', 'titel' => 'Agreed title']], 'not allowed: titel'];
        yield 'the key itself' => [['correction' => ['title' => 'Agreed title']], 'Invalid or doubly mapped'];
        yield 'a run that is not in the bundle' => [['processing_key' => 'aproved-run', 'corrections' => ['title' => 'Agreed title']], 'Unmapped production binding run'];
        yield 'a sermon of another service' => [['target_sermon_id' => 9001, 'corrections' => ['title' => 'Agreed title']], 'identity differs from census'];
        yield 'a reference that is not one' => [['corrections' => ['reference' => 'Romanss 5']], 'not allowed: reference'];
        yield 'a list instead of fields' => [['corrections' => ['Agreed title']], 'Invalid production binding corrections'];
    }

    /**
     * The operator's agreed corrections reach the binding only through the mapping, so an entry that
     * matches nothing has to stop the command rather than leave the row with the local text.
     *
     * @param  array<string, mixed>  $entry
     */
    #[Test]
    #[DataProvider('mistypedCorrections')]
    public function the_command_refuses_a_correction_it_cannot_place(array $entry, string $message): void
    {
        [$target, $bundle] = $this->fixture(occupants: [
            ['id' => 9001, 'slug' => 'another-service', 'date' => '2026-08-09', 'service' => 'morning', 'audio_file_path' => null],
        ]);
        file_put_contents($this->folder.'/bundle.json', CanonicalJson::encodeReadable($bundle));
        file_put_contents($this->folder.'/mapping.json', CanonicalJson::encodeReadable([
            ['processing_key' => 'approved-run', 'target_sermon_id' => $target->id, ...$entry],
        ]));

        $this->artisan('historic-import:bind-production-sermons', [
            '--bundle' => $this->folder.'/bundle.json', '--census' => $this->folder.'/census.jsonl',
            '--mapping' => $this->folder.'/mapping.json', '--output' => $this->folder.'/bound.json',
        ])->expectsOutputToContain($message)->assertFailed();
        $this->assertFileDoesNotExist($this->folder.'/bound.json');
    }

    #[Test]
    public function an_explicit_create_with_no_census_match_creates_and_reruns(): void
    {
        [$target, $bundle] = $this->fixture();
        $bundle['services'][0]['date'] = '2026-08-09';
        $bundle['services'][0]['media_graph']['publications'][0]['date'] = '2026-08-09';
        $bundle['services'][0]['media_graph']['logical_hash'] = app(HistoricProcessingResultInventory::class)->logicalHash($bundle['services'][0]['media_graph']);
        $bound = $this->bind($this->rehash($bundle), null);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $plan = $importer->prepareService($bound);
        $result = $importer->importService($bound, $plan->planHash);
        $this->assertNotSame($target->id, $result['processing_log']->sermon_id);
        $this->assertDatabaseCount('sermons', 2);
        $this->assertSame('old.mp3', $target->fresh()->audio_file_path);
        $second = $importer->prepareService($bound);
        $this->assertSame('already_present', $second->classification, $second->reason);
    }

    #[Test]
    public function a_census_without_media_hashes_is_rejected(): void
    {
        [$target, $bundle] = $this->fixture();
        app(ProductionCensusExporter::class)->export($this->folder.'/no-hashes.jsonl', true);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('media hashes');
        app(ProductionSermonBinding::class)->bind($bundle, $this->folder.'/no-hashes.jsonl', [
            ['processing_key' => 'approved-run', 'target_sermon_id' => $target->id],
        ]);
    }

    #[Test]
    public function a_held_service_cannot_be_smuggled_in_as_an_explicit_create(): void
    {
        [, $bundle] = $this->fixture(718);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unmapped census sermon');
        $this->bind($bundle, null);
    }

    #[Test]
    public function changed_retained_bytes_block_a_replay_after_replacement(): void
    {
        [$target, $bundle] = $this->fixture();
        $bound = $this->bind($bundle, $target->id);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $plan = $importer->prepareService($bound);
        $importer->importService($bound, $plan->planHash);
        Storage::disk('binding_old')->put('old.mp3', 'bad audio');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('census');
        $importer->prepareService($bound);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function an_old_processing_identity_with_the_same_source_hash_may_only_point_at_the_bound_target(bool $conflicting): void
    {
        [$target, $bundle] = $this->fixture();
        MediaProcessingLog::factory()->livestream()->completed()->create([
            'file_hash' => $bundle['services'][0]['media_graph']['run']['file_hash'],
            'sermon_id' => $conflicting ? Sermon::factory()->create()->id : $target->id,
        ]);
        $bound = $this->bind($bundle, $target->id);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $plan = $importer->prepareService($bound);
        if ($conflicting) {
            $this->assertSame('conflict', $plan->classification);
            $this->expectException(RuntimeException::class);
            $importer->importService($bound, $plan->planHash);

            return;
        }
        $this->assertSame('create', $plan->classification, $plan->reason);
        $result = $importer->importService($bound, $plan->planHash);
        $this->assertSame($target->id, $result['processing_log']->sermon_id);
        $this->assertDatabaseCount('sermons', 1);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function scripture_outcomes_survive_both_changed_and_unchanged_public_slugs(bool $sameSlug): void
    {
        [$target, $bundle] = $this->fixture();
        $graph = $bundle['services'][0]['media_graph'];
        $slug = $sameSlug ? $target->slug : $graph['publications'][0]['slug'];
        $graph['publications'][0]['slug'] = $slug;
        $outcome = $graph['publications'][0]['scripture_passage_outcome'];
        $graph['metadata']['historic_import']['scripture_passage_outcomes'] = [$slug => $outcome];
        $graph['logical_hash'] = app(HistoricProcessingResultInventory::class)->logicalHash($graph);
        $bundle['services'][0]['media_graph'] = $graph;
        $bound = $this->bind($this->rehash($bundle), $target->id);
        $this->assertSame([$target->slug => $outcome], $bound['services'][0]['media_graph']['metadata']['historic_import']['scripture_passage_outcomes']);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function operation_owned_apply_and_audit_preserve_the_binding_without_staging(bool $withBinding): void
    {
        [$target, $bundle] = $this->fixture();
        $bound = $withBinding ? $this->bind($bundle, $target->id) : $bundle;
        $operation = HistoricImportOperation::query()->create([
            'operation_id' => 'historic-'.str_repeat('a', 32),
            'binding_hash' => str_repeat('b', 64), 'batch_key' => 'wp33',
            'manifest_hashes' => ['video' => $bound['bundle_hash']],
            'plan_hash' => str_repeat('c', 64), 'target_fingerprint' => str_repeat('d', 64),
            'runtime_fingerprint' => str_repeat('e', 64), 'notification_mode' => 'external_disabled',
        ]);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $plan = $importer->prepareService($bound, 0, $operation);
        $result = DB::transaction(fn (): array => $importer->persistPreparedService($plan, $plan->planHash));
        $this->assertStringStartsWith('historic-import/'.$operation->operation_id.'/', $result['processing_log']->sermon->audio_file_path);
        if ($withBinding) {
            $this->assertStringContainsString('/production-bindings/', $target->fresh()->audio_file_path);
            $this->assertSame('already_present', $importer->prepareService($bound, 0, $operation)->classification);
        }
        Storage::disk('historic_staging')->delete('approved.mp3');
        $audit = $importer->prepareServiceForAudit($bound);
        $this->assertSame('already_present', $audit->classification, $audit->reason);
        $this->assertSame('old audio', Storage::disk('binding_old')->get('old.mp3'));
    }

    #[Test]
    public function a_replacement_keeps_every_hand_entered_detail_and_records_what_it_did_not_apply(): void
    {
        $preacher = Preacher::factory()->create(['name' => 'Production Preacher']);
        [$target, $bundle] = $this->fixture(null, [
            'source_type' => 'manual',
            'title' => 'Production title', 'preacher' => 'Production Preacher', 'preacher_id' => $preacher->id,
            'reference' => 'Colossians 1:15-20', 'series' => 'Production series',
            'summary' => 'Production summary', 'points' => ['Production point'], 'show_summary' => true,
        ]);
        $bound = $this->bind($bundle, $target->id);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $plan = $importer->prepareService($bound);
        $importer->importService($bound, $plan->planHash);
        $target->refresh();

        $this->assertSame('Production title', $target->title);
        $this->assertSame('curated', $target->title_provenance->value);
        $this->assertSame('Production Preacher', $target->preacher);
        $this->assertSame($preacher->id, $target->preacher_id);
        $this->assertSame('Colossians 1:15-20', $target->reference);
        $this->assertSame('Production series', $target->series);
        $this->assertSame('Production summary', $target->summary);
        $this->assertSame(['Production point'], $target->points);
        $this->assertTrue($target->show_summary);
        $this->assertSame('production-public-address', $target->slug);
        $this->assertStringContainsString('production-bindings/', $target->audio_file_path);

        $entry = $target->getAttribute('media_replacement_history')[0];
        $this->assertSame('Approved local title', $entry['unapplied_local_values']['title']);
        $this->assertSame('Approved local summary', $entry['unapplied_local_values']['summary']);
        $this->assertSame('Unknown', $entry['unapplied_local_values']['preacher']);
        $this->assertArrayHasKey('reference', $entry['unapplied_local_values']);
        $this->assertSame([], $entry['filled_from_local']);
        $this->assertSame([], $entry['corrections_applied']);

        $again = $importer->prepareService($bound);
        $this->assertSame('already_present', $again->classification, $again->reason);
    }

    #[Test]
    public function a_pipeline_made_row_takes_the_local_text_and_keeps_its_address(): void
    {
        $production = Preacher::factory()->create(['name' => 'Production Preacher']);
        $local = Preacher::factory()->create(['name' => 'Local Preacher']);
        $passage = ScripturePassage::factory()->create(['normalized_reference' => 'Romans 5:1-11']);
        [$target, $bundle] = $this->fixture(null, [
            'source_type' => 'livestream', 'title_provenance' => null,
            'title' => 'Old pipeline title', 'preacher' => 'Production Preacher', 'preacher_id' => $production->id,
            'reference' => 'Romans 5:1', 'series' => 'Old series',
            'summary' => 'Old pipeline summary', 'points' => ['Old point'], 'meta_description' => 'Old description',
        ], localOverrides: [
            'reference' => 'Romans 5:1-11', 'scripture_passage_id' => $passage->id, 'series' => 'Romans', 'points' => ['Local point'],
            'meta_description' => 'Local description', 'preacher' => 'Local Preacher', 'preacher_id' => $local->id,
            'preacher_source' => 'speaker_model',
        ]);
        $bound = $this->bind($bundle, $target->id);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);
        $target->refresh();

        $this->assertSame('Approved local title', $target->title);
        $this->assertSame('Romans 5:1-11', $target->reference);
        $this->assertSame($passage->id, $target->scripture_passage_id);
        $this->assertSame('Old series', $target->series, 'X20: a series the website has is never renamed.');
        $this->assertSame('Approved local summary', $target->summary);
        $this->assertSame('Local description', $target->meta_description);
        $this->assertSame(['Local point'], $target->points);
        $this->assertSame('Local Preacher', $target->preacher);
        $this->assertSame($local->id, $target->preacher_id);
        $this->assertSame('production-public-address', $target->slug);
        $this->assertSame([['Romans', 5]], $target->scriptureFilters()->get()
            ->map(fn ($filter): array => [$filter->bible_book, $filter->bible_chapter])->all());

        $entry = $target->getAttribute('media_replacement_history')[0];
        $this->assertSame('Old pipeline title', $entry['replaced_from_local']['title']);
        $this->assertSame('Romans 5:1', $entry['replaced_from_local']['reference']);
        $this->assertSame('Production Preacher', $entry['replaced_from_local']['preacher']);
        $this->assertArrayNotHasKey('series', $entry['replaced_from_local']);
        $this->assertSame('Romans', $entry['unapplied_local_values']['series']);
        $this->assertSame([], array_intersect_key($entry['unapplied_local_values'], array_flip(['title', 'reference', 'summary', 'points', 'preacher'])));
        $this->assertSame('already_present', $importer->prepareService($bound)->classification);
    }

    /** Saving the admin form marks the placeholder `manual`, and it is still nobody's name. */
    #[Test]
    #[TestWith(['default'])]
    #[TestWith(['manual'])]
    public function a_pipeline_made_row_keeps_its_preacher_when_the_local_one_is_the_placeholder(string $localSource): void
    {
        $production = Preacher::factory()->create(['name' => 'Production Preacher']);
        $placeholder = Preacher::factory()->create(['name' => 'Visiting Speaker']);
        [$target, $bundle] = $this->fixture(null, [
            'source_type' => 'video_upload', 'title_provenance' => null,
            'preacher' => 'Production Preacher', 'preacher_id' => $production->id,
        ], localOverrides: ['preacher' => 'Visiting Speaker', 'preacher_id' => $placeholder->id, 'preacher_source' => $localSource]);
        $bound = $this->bind($bundle, $target->id);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);
        $target->refresh();

        $this->assertSame('Production Preacher', $target->preacher);
        $this->assertSame($production->id, $target->preacher_id);
        $this->assertSame('Approved local title', $target->title);
        $entry = $target->getAttribute('media_replacement_history')[0];
        $this->assertArrayNotHasKey('preacher', $entry['replaced_from_local']);
        $this->assertSame('Visiting Speaker', $entry['unapplied_local_values']['preacher']);
    }

    #[Test]
    public function a_curated_title_on_a_pipeline_made_row_is_kept(): void
    {
        [$target, $bundle] = $this->fixture(null, ['source_type' => 'livestream', 'title' => 'Hand title']);
        $bound = $this->bind($bundle, $target->id);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);
        $target->refresh();

        $this->assertSame('Hand title', $target->title);
        $this->assertSame('Approved local summary', $target->summary);
        $this->assertSame('Approved local title', $target->getAttribute('media_replacement_history')[0]['unapplied_local_values']['title']);
    }

    #[Test]
    public function a_curated_reference_on_a_pipeline_made_row_is_kept_with_its_passage_and_filters(): void
    {
        $byHand = ScripturePassage::factory()->create(['normalized_reference' => 'Romans 8:1-11']);
        $local = ScripturePassage::factory()->create(['normalized_reference' => 'John 3:16']);
        [$target, $bundle] = $this->fixture(null, [
            'source_type' => 'livestream', 'title_provenance' => null, 'reference_provenance' => 'curated',
            'reference' => 'Romans 8:1-11', 'scripture_passage_id' => $byHand->id,
        ], localOverrides: ['reference' => 'John 3:16', 'scripture_passage_id' => $local->id]);
        $bound = $this->bind($bundle, $target->id);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);
        $target->refresh();

        $this->assertSame('Romans 8:1-11', $target->reference);
        $this->assertSame($byHand->id, $target->scripture_passage_id);
        $this->assertSame([['Romans', 8]], $this->filters($target));
        $this->assertSame('Approved local title', $target->title, 'The rest of the row still takes the local text.');
        $this->assertSame('John 3:16', $target->getAttribute('media_replacement_history')[0]['unapplied_local_values']['reference']);
    }

    /**
     * A replacement gives the row the local run's source type, so the row as it was first made decides
     * whose text it is: a second replacement must not take a hand-entered row for a pipeline-made one.
     */
    #[Test]
    #[TestWith(['manual', true])]
    #[TestWith(['livestream', false])]
    public function a_second_replacement_treats_the_row_as_the_first_one_did(string $firstMade, bool $textKept): void
    {
        $first = Preacher::factory()->create(['name' => 'First Preacher']);
        $second = Preacher::factory()->create(['name' => 'Second Preacher']);
        $passage = ScripturePassage::factory()->create(['normalized_reference' => 'Romans 8:1-11']);
        $localPassage = ScripturePassage::factory()->create(['normalized_reference' => 'John 3:16']);
        $production = ['title' => 'First title', 'reference' => 'Romans 8:1-11', 'series' => 'First series', 'preacher' => 'First Preacher'];
        [$target, $bundle] = $this->fixture(null, [
            'source_type' => $firstMade, 'title_provenance' => null, 'scripture_passage_id' => $passage->id,
            'preacher_id' => $first->id, 'preacher_source' => 'id3', ...$production,
        ], localOverrides: ['source_type' => 'livestream', 'series' => 'Local series']);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $bound = $this->bind($bundle, $target->id);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);
        $this->assertSame('livestream', $target->refresh()->source_type?->value);
        $this->recordCensusAgain();

        $local = ['title' => 'Second title', 'reference' => 'John 3:16', 'series' => 'Second series', 'preacher' => 'Second Preacher'];
        $bound = $this->bindWith($this->localBundle([
            'source_type' => 'livestream', 'preacher_id' => $second->id, 'preacher_source' => 'speaker_model',
            'scripture_passage_id' => $localPassage->id, ...$local,
        ], [], 'second-run', str_repeat('f', 64)), ['processing_key' => 'second-run', 'target_sermon_id' => $target->id]);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);
        $target->refresh();

        $this->assertCount(2, $target->getAttribute('media_replacement_history'));
        $this->assertSame('second-run', $target->livestream_processing_id);
        $this->assertSame($textKept ? $production : [...$local, 'series' => 'First series'], $target->only(array_keys($local)));
        $this->assertSame($textKept ? $first->id : $second->id, $target->preacher_id);
        $this->assertSame($textKept ? [['Romans', 8]] : [['John', 3]], $this->filters($target));
    }

    /** @return iterable<string, array{array<string, mixed>|null, bool}> */
    public static function censusRowsByOrigin(): iterable
    {
        $replaced = static fn (mixed ...$firstMade): array => array_map(
            static fn (mixed $source): array => ['previous_row' => ['source_type' => $source]],
            array_values($firstMade),
        );

        yield 'no row' => [null, false];
        yield 'typed in' => [['source_type' => 'manual'], false];
        yield 'made by the pipeline' => [['source_type' => 'video_upload', 'media_replacement_history' => null], true];
        yield 'no replacements yet' => [['source_type' => 'livestream', 'media_replacement_history' => '[]'], true];
        yield 'typed in, then replaced' => [['source_type' => 'livestream', 'media_replacement_history' => json_encode($replaced('manual', 'livestream'))], false];
        yield 'pipeline-made, then replaced' => [['source_type' => 'livestream', 'media_replacement_history' => json_encode($replaced('audio_upload', 'livestream'))], true];
        yield 'history already decoded' => [['source_type' => 'livestream', 'media_replacement_history' => $replaced('manual')], false];
        yield 'oldest source type empty' => [['source_type' => 'livestream', 'media_replacement_history' => json_encode($replaced(null, 'livestream'))], false];
        yield 'oldest source type unknown' => [['source_type' => 'livestream', 'media_replacement_history' => json_encode($replaced('cassette'))], false];
        yield 'oldest source type not text' => [['source_type' => 'livestream', 'media_replacement_history' => json_encode($replaced(['livestream']))], false];
        yield 'oldest row missing' => [['source_type' => 'livestream', 'media_replacement_history' => '[{"binding_hash":"a"}]'], false];
        yield 'oldest entry not a record' => [['source_type' => 'livestream', 'media_replacement_history' => '["a"]'], false];
        yield 'history not a list' => [['source_type' => 'livestream', 'media_replacement_history' => '{"a":1}'], false];
        yield 'history unreadable' => [['source_type' => 'livestream', 'media_replacement_history' => '[{'], false];
    }

    /** @param array<string, mixed>|null $row */
    #[Test]
    #[DataProvider('censusRowsByOrigin')]
    public function a_census_row_is_pipeline_made_only_when_its_first_making_proves_it(?array $row, bool $expected): void
    {
        $this->assertSame($expected, ProductionSermonBinding::isPipelineMade($row));
    }

    /**
     * X18, the first reproduced loss (IR1). The title is marked curated by the form and the preacher
     * `manual`. Nothing marks a series corrected by hand, so any series the row has stays (X20).
     */
    #[Test]
    public function text_corrected_in_the_admin_form_survives_the_replacement_of_a_pipeline_made_row(): void
    {
        $guess = Preacher::factory()->create(['name' => 'Pipeline Guess']);
        $corrected = Preacher::factory()->create(['name' => 'Corrected Preacher']);
        $local = Preacher::factory()->create(['name' => 'Local Preacher']);
        [$target, $bundle] = $this->fixture(null, [
            'source_type' => 'livestream', 'title_provenance' => 'ai_analysis', 'title' => 'Old pipeline title',
            'preacher' => 'Pipeline Guess', 'preacher_id' => $guess->id, 'preacher_source' => 'speaker_model', 'preacher_confidence' => 0.4,
            'series' => 'Old pipeline series', 'summary' => 'Old pipeline summary',
        ], localOverrides: [
            'series' => 'Local series', 'preacher' => 'Local Preacher', 'preacher_id' => $local->id, 'preacher_source' => 'speaker_model',
        ]);

        $this->actingAs(User::factory()->crockenhillAdmin()->create(['is_admin' => true]));
        Livewire::test(EditSermon::class, ['sermon' => $target])
            ->set('form.title', 'Corrected title')
            ->set('form.preacherId', $corrected->id)
            ->set('form.series', 'Corrected series')
            ->call('save')
            ->assertHasNoErrors();
        $this->recordCensusAgain();

        $bound = $this->bind($bundle, $target->id);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);
        $target->refresh();

        $this->assertSame('Corrected title', $target->title);
        $this->assertSame('Corrected Preacher', $target->preacher);
        $this->assertSame($corrected->id, $target->preacher_id);
        $this->assertSame('manual', $target->preacher_source?->value);
        $this->assertSame('Corrected series', $target->series);
        $this->assertSame('Approved local summary', $target->summary, 'X16 still replaces what nobody corrected.');

        $entry = $target->getAttribute('media_replacement_history')[0];
        $this->assertSame(['summary'], array_values(array_intersect(array_keys($entry['replaced_from_local']), ['title', 'series', 'summary', 'preacher', 'preacher_id', 'preacher_source'])));
        $this->assertSame('Approved local title', $entry['unapplied_local_values']['title']);
        $this->assertSame('Local Preacher', $entry['unapplied_local_values']['preacher']);
        $this->assertSame('already_present', $importer->prepareService($bound)->classification);
    }

    /**
     * X20: the local run often gives a series a longer name, and taking it would split the series.
     *
     * @param  array<string, string>  $corrections
     */
    #[Test]
    #[TestWith(['Romans', [], 'Romans'])]
    #[TestWith([null, [], 'The Book of Romans'])]
    #[TestWith([' ', [], 'The Book of Romans'])]
    #[TestWith(['Acts', ['series' => 'Romans'], 'Romans'])]
    public function a_series_on_a_pipeline_made_row_stays_unless_it_is_blank_or_corrected(?string $production, array $corrections, string $expected): void
    {
        [$target, $bundle] = $this->fixture(null, [
            'source_type' => 'livestream', 'series' => $production,
        ], localOverrides: ['series' => 'The Book of Romans']);
        $bound = $this->bind($bundle, $target->id, $corrections);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);

        $this->assertSame($expected, $target->refresh()->series);
        $this->assertSame('already_present', $importer->prepareService($bound)->classification);
    }

    /** @return iterable<string, array{mixed, mixed}> */
    public static function blankLocalValues(): iterable
    {
        yield 'null' => [null, null];
        yield 'an empty string and an empty list' => ['', []];
        yield 'whitespace and a list of blanks' => [" \n ", ['', '  ']];
        yield 'an empty structured point' => ['', [['point' => ' ', 'sub_points' => []]]];
    }

    /** X18, the second reproduced loss (IR1). */
    #[Test]
    #[DataProvider('blankLocalValues')]
    public function a_blank_local_value_never_replaces_a_filled_one_on_a_pipeline_made_row(?string $text, ?array $points): void
    {
        $passage = ScripturePassage::factory()->create(['normalized_reference' => 'Romans 8:1-11']);
        $production = [
            'reference' => 'Romans 8:1-11', 'series' => 'Production series', 'summary' => 'Production summary',
            'meta_description' => 'Production description', 'points' => ['Production point'],
        ];
        [$target, $bundle] = $this->fixture(null, [
            'source_type' => 'livestream', 'title_provenance' => null, 'title' => 'Old pipeline title',
            'scripture_passage_id' => $passage->id, ...$production,
        ], localOverrides: [
            'reference' => null, 'series' => null, 'summary' => $text, 'meta_description' => $text, 'points' => $points,
        ]);
        $bound = $this->bind($bundle, $target->id);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);
        $target->refresh();

        $this->assertSame($production, $target->only(array_keys($production)));
        $this->assertSame($passage->id, $target->scripture_passage_id);
        $this->assertSame([['Romans', 8]], $this->filters($target));
        $this->assertSame('Approved local title', $target->title, 'A filled local value still replaces.');

        $entry = $target->getAttribute('media_replacement_history')[0];
        $this->assertSame([], array_intersect_key($entry['replaced_from_local'], [...$production, 'scripture_passage_id' => null]));
        $this->assertSame('Old pipeline title', $entry['replaced_from_local']['title']);
        $this->assertSame('already_present', $importer->prepareService($bound)->classification);
    }

    /** The passage and the filters belong to the reference: they stay with it, or follow the one that replaces it. */
    #[Test]
    #[TestWith(['Romans 8:1-11', true])]
    #[TestWith(['Romans 8:1–11', true])]
    #[TestWith(['John 3:16', false])]
    public function a_local_reference_without_a_passage_only_drops_productions_link_when_the_reference_changes(string $local, bool $kept): void
    {
        $passage = ScripturePassage::factory()->create(['normalized_reference' => 'Romans 8:1-11']);
        [$target, $bundle] = $this->fixture(null, [
            'source_type' => 'livestream', 'reference' => 'Romans 8:1-11', 'scripture_passage_id' => $passage->id,
        ], localOverrides: ['reference' => 'Genesis 1:1']);
        $bundle = $this->withPublication($bundle, [
            'reference' => $local, 'scripture_passage' => null, 'scripture_filters' => [],
            'scripture_passage_outcome' => ['status' => 'approved_absent', 'reason' => 'not_found'],
        ]);
        $bound = $this->bind($bundle, $target->id);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);
        $target->refresh();

        $this->assertSame($kept ? 'Romans 8:1-11' : 'John 3:16', $target->reference);
        $this->assertSame($kept ? $passage->id : null, $target->scripture_passage_id);
        $this->assertSame($kept ? [['Romans', 8]] : [['John', 3]], $this->filters($target));
    }

    /** `preacher_source = manual` is a person's answer: the name, profile, source and confidence all stay. */
    #[Test]
    public function a_preacher_set_by_hand_on_a_pipeline_made_row_is_kept_whole(): void
    {
        $byHand = Preacher::factory()->create(['name' => 'Hand Set Preacher']);
        $local = Preacher::factory()->create(['name' => 'Local Preacher']);
        [$target, $bundle] = $this->fixture(null, [
            'source_type' => 'video_upload', 'preacher' => 'Hand Set Preacher', 'preacher_id' => $byHand->id,
            'preacher_source' => 'manual', 'preacher_confidence' => null, 'needs_preacher_review' => false,
        ], localOverrides: [
            'preacher' => 'Local Preacher', 'preacher_id' => $local->id, 'preacher_source' => 'speaker_model',
            'preacher_confidence' => 0.9, 'needs_preacher_review' => true,
        ]);
        $bound = $this->bind($bundle, $target->id);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);
        $target->refresh();

        $this->assertSame('Hand Set Preacher', $target->preacher);
        $this->assertSame($byHand->id, $target->preacher_id);
        $this->assertSame('manual', $target->preacher_source?->value);
        $this->assertNull($target->preacher_confidence);
        $this->assertFalse($target->needs_preacher_review);
        $this->assertSame([], array_intersect_key(
            $target->getAttribute('media_replacement_history')[0]['replaced_from_local'],
            array_flip(ProductionSermonBinding::PIPELINE_PREACHER_FIELDS),
        ));
    }

    #[Test]
    public function the_same_preacher_without_a_local_profile_keeps_productions_profile(): void
    {
        $preacher = Preacher::factory()->create(['name' => 'Same Preacher']);
        [$target, $bundle] = $this->fixture(null, [
            'source_type' => 'livestream', 'preacher' => 'Same Preacher', 'preacher_id' => $preacher->id, 'preacher_source' => 'id3',
        ]);
        $bundle = $this->withPublication($bundle, [
            'preacher' => null, 'preacher_display_name' => 'Same Preacher', 'preacher_source' => 'speaker_model',
        ]);
        $bound = $this->bind($bundle, $target->id);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);
        $target->refresh();

        $this->assertSame($preacher->id, $target->preacher_id);
        $this->assertSame('id3', $target->preacher_source?->value);
    }

    #[Test]
    public function a_correction_over_a_blank_local_value_records_that_the_local_run_had_none(): void
    {
        [$target, $bundle] = $this->fixture(null, ['source_type' => 'manual', 'series' => 'Misspelt sereis'], localOverrides: ['series' => null]);
        $bound = $this->bind($bundle, $target->id, ['series' => 'Misspelt series']);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);

        $applied = $target->refresh()->getAttribute('media_replacement_history')[0]['corrections_applied']['series'];
        $this->assertSame('Misspelt series', $target->series);
        $this->assertSame('Misspelt sereis', $applied['production']);
        $this->assertNull($applied['local']);
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function blankedAfterReplacement(): iterable
    {
        yield 'nothing' => [[], []];
        yield 'series' => [['series' => null], ['series']];
        yield 'summary' => [['summary' => '  '], ['summary']];
        yield 'description' => [['meta_description' => ''], ['meta_description']];
        yield 'points as an empty list' => [['points' => []], ['points']];
        yield 'points as a list of blanks' => [['points' => ['', ' ']], ['points']];
        yield 'passage alone' => [['scripture_passage_id' => null], ['scripture_passage_id']];
        yield 'reference with its passage' => [['reference' => null, 'scripture_passage_id' => null], ['reference', 'scripture_passage_id']];
        yield 'another reference with no passage' => [['reference' => 'John 3:16', 'scripture_passage_id' => null], []];
        yield 'profile alone' => [['preacher_id' => null], ['preacher_id']];
        yield 'another preacher with no profile' => [['preacher' => 'Someone Else', 'preacher_id' => null], []];
        yield 'text changed, not emptied' => [['title' => 'Edited since', 'series' => 'Edited since', 'points' => ['Edited since']], []];
    }

    /**
     * X18: the exact audit's check of a replaced row against the row its replacement recorded.
     *
     * @param  array<string, mixed>  $since
     * @param  list<string>  $expected
     */
    #[Test]
    #[DataProvider('blankedAfterReplacement')]
    public function a_field_filled_before_a_replacement_and_blank_after_it_is_named(array $since, array $expected): void
    {
        [$target, $entry] = $this->replacedRow([
            'reference' => 'Romans 8:1-11', 'series' => 'Production series', 'summary' => 'Production summary',
            'meta_description' => 'Production description', 'points' => ['Production point'],
        ]);
        $target->forceFill($since)->saveQuietly();

        $blanked = app(ProductionSermonBinding::class)->blankedFields($entry);

        $this->assertSame(
            array_map(static fn (string $field): string => "production_sermon.{$target->id}.{$field}", $expected),
            array_column($blanked, 'path'),
        );
    }

    #[Test]
    public function fields_blank_before_a_replacement_may_stay_blank(): void
    {
        [$target, $entry] = $this->replacedRow([
            'reference' => null, 'scripture_passage_id' => null, 'series' => null, 'summary' => null,
            'meta_description' => null, 'points' => [], 'preacher_id' => null,
        ], ['summary' => null, 'series' => null, 'points' => null]);

        $this->assertNull($target->series);
        $this->assertNull($target->summary);
        $this->assertSame([], app(ProductionSermonBinding::class)->blankedFields($entry));
    }

    #[Test]
    public function lost_scripture_filters_are_named_while_the_reference_is_the_same(): void
    {
        [$target, $entry] = $this->replacedRow(['reference' => 'Romans 8:1-11']);
        $target->scriptureFilters()->delete();
        $bindings = app(ProductionSermonBinding::class);

        $this->assertSame(["production_sermon.{$target->id}.scripture_filters"], array_column($bindings->blankedFields($entry), 'path'));

        $target->forceFill(['reference' => 'John 3:16', 'scripture_passage_id' => null])->saveQuietly();

        $this->assertSame([], $bindings->blankedFields($entry));
    }

    /** Without the recorded row there is nothing to compare with, and that is not a pass. */
    #[Test]
    #[TestWith(['none'])]
    #[TestWith(['twice'])]
    #[TestWith(['row missing'])]
    #[TestWith(['field missing'])]
    #[TestWith(['filters missing'])]
    #[TestWith(['sermon missing'])]
    public function a_replacement_whose_record_is_not_usable_is_refused(string $case): void
    {
        [$target, $entry] = $this->replacedRow(['series' => 'Production series']);
        $record = $target->getAttribute('media_replacement_history')[0];
        $history = match ($case) {
            'none' => [],
            'twice' => [$record, $record],
            'row missing' => [array_diff_key($record, ['previous_row' => true])],
            'field missing' => [[...$record, 'previous_row' => array_diff_key($record['previous_row'], ['series' => true])]],
            'filters missing' => [array_diff_key($record, ['previous_scripture_filters' => true])],
            'sermon missing' => [$record],
        };
        $target->forceFill(['media_replacement_history' => $history])->saveQuietly();
        if ($case === 'sermon missing') {
            MediaProcessingLog::query()->where('sermon_id', $target->id)->update(['sermon_id' => null]);
            $target->deleteQuietly();
        }

        $this->assertSame(
            [match ($case) {
                'field missing' => "production_sermon.{$target->id}.series",
                'filters missing' => "production_sermon.{$target->id}.scripture_filters",
                default => "production_sermon.{$target->id}.media_replacement_history",
            }],
            array_column(app(ProductionSermonBinding::class)->blankedFields($entry), 'path'),
        );
    }

    #[Test]
    public function a_section_target_is_checked_as_the_main_one_is(): void
    {
        [$main, $partner, $bundle, $sectionKey] = $this->partnerTalkFixture();
        $partner->forceFill(['series' => 'Partner series'])->saveQuietly();
        $this->recordCensusAgain();
        $bound = $this->bindWith($bundle, [
            'processing_key' => 'approved-run', 'target_sermon_id' => $main->id, 'section_targets' => [$sectionKey => $partner->id],
        ]);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);
        $bindings = app(ProductionSermonBinding::class);
        $entry = $bindings->forService($bound, 0);

        $this->assertSame([], $bindings->blankedFields($entry));

        $partner->refresh()->forceFill(['series' => null])->saveQuietly();

        $this->assertSame(["production_sermon.{$partner->id}.series"], array_column($bindings->blankedFields($entry), 'path'));
    }

    /** X10 on a pipeline-made row (727): the binding's corrections restore the website's title and reference. */
    #[Test]
    public function corrections_on_a_pipeline_made_row_restore_the_production_text_and_are_not_recorded_as_replaced(): void
    {
        $local = ScripturePassage::factory()->create(['normalized_reference' => '2 Chronicles 1:1-13']);
        $website = ScripturePassage::factory()->create(['normalized_reference' => 'Colossians 2:2-3']);
        [$target, $bundle] = $this->fixture(null, [
            'source_type' => 'video_upload', 'title_provenance' => null,
            'title' => 'Discovering Hidden Treasures of Wisdom in Christ', 'reference' => 'Colossians 2:2-3',
            'scripture_passage_id' => $website->id, 'summary' => 'Old pipeline summary',
        ], localOverrides: ['reference' => '2 Chronicles 1:1-13', 'scripture_passage_id' => $local->id]);
        $bound = $this->bind($bundle, $target->id, [
            'title' => 'Discovering Hidden Treasures of Wisdom in Christ', 'reference' => 'Colossians 2:2-3',
        ]);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);
        $target->refresh();

        $this->assertSame('Discovering Hidden Treasures of Wisdom in Christ', $target->title);
        $this->assertSame(SermonTitleProvenance::Curated, $target->title_provenance);
        $this->assertSame('Colossians 2:2-3', $target->reference);
        $this->assertSame(SermonReferenceProvenance::Curated, $target->reference_provenance);
        $this->assertSame($website->id, $target->scripture_passage_id);
        $this->assertSame('Approved local summary', $target->summary);
        $this->assertSame([['Colossians', 2]], $target->scriptureFilters()->get()
            ->map(fn ($filter): array => [$filter->bible_book, $filter->bible_chapter])->all());

        $entry = $target->getAttribute('media_replacement_history')[0];
        $this->assertSame([], array_intersect_key($entry['replaced_from_local'], array_flip(['title', 'reference', 'scripture_passage_id'])));
        $this->assertSame('Old pipeline summary', $entry['replaced_from_local']['summary']);
        $this->assertSame('Approved local title', $entry['corrections_applied']['title']['local']);
        $this->assertSame('2 Chronicles 1:1-13', $entry['corrections_applied']['reference']['local']);
        $this->assertSame('already_present', $importer->prepareService($bound)->classification);
    }

    #[Test]
    public function the_production_scripture_filters_survive_a_replacement(): void
    {
        [$target, $bundle] = $this->fixture();
        $bound = $this->bind($bundle, $target->id);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);

        $filters = $target->scriptureFilters()->get();
        $this->assertCount(1, $filters);
        $this->assertSame('Romans', $filters[0]->bible_book);
        $this->assertSame(8, $filters[0]->bible_chapter);
    }

    #[Test]
    public function an_empty_production_summary_is_filled_and_a_non_empty_one_is_kept(): void
    {
        [$target, $bundle] = $this->fixture(null, ['summary' => null, 'meta_description' => 'Production description']);
        $bound = $this->bind($bundle, $target->id);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);
        $target->refresh();

        $this->assertSame('Approved local summary', $target->summary);
        $this->assertSame('Production description', $target->meta_description);
        $entry = $target->getAttribute('media_replacement_history')[0];
        $this->assertSame(['summary' => 'Approved local summary'], array_intersect_key($entry['filled_from_local'], ['summary' => 1]));
        $this->assertArrayNotHasKey('summary', $entry['unapplied_local_values']);
    }

    #[Test]
    public function a_listed_correction_replaces_the_production_value_and_is_recorded(): void
    {
        [$target, $bundle] = $this->fixture(null, ['title' => 'Persistant prayer']);
        $bundle = $this->asEveningService($bundle);
        $bound = $this->bind($bundle, $target->id, ['service' => 'evening', 'title' => 'Persistent prayer']);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);
        $target->refresh();

        $this->assertSame('evening', $target->service->value);
        $this->assertSame('Persistent prayer', $target->title);
        $applied = $target->getAttribute('media_replacement_history')[0]['corrections_applied'];
        $this->assertSame('morning', $applied['service']['production']);
        $this->assertSame('evening', $applied['service']['applied']);
        $this->assertSame('Persistant prayer', $applied['title']['production']);
        $this->assertSame('already_present', $importer->prepareService($bound)->classification);
    }

    #[Test]
    public function a_service_mismatch_needs_a_correction_to_bind(): void
    {
        [$target, $bundle] = $this->fixture();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('identity differs');
        $this->bind($this->asEveningService($bundle), $target->id);
    }

    #[Test]
    #[TestWith([['slug' => 'other']])]
    #[TestWith([['preacher_id' => '3']])]
    #[TestWith([['bogus' => 'x']])]
    #[TestWith([['service' => 'midnight']])]
    #[TestWith([['title' => '']])]
    public function an_unlisted_or_malformed_correction_is_refused(array $corrections): void
    {
        [$target, $bundle] = $this->fixture();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('correction');
        $this->bind($bundle, $target->id, $corrections);
    }

    #[Test]
    public function the_binding_hash_covers_the_corrections(): void
    {
        [$target, $bundle] = $this->fixture();
        $plain = $this->bind($bundle, $target->id);
        $corrected = $this->bind($bundle, $target->id, ['title' => 'Corrected title']);
        $this->assertNotSame($plain['production_binding']['binding_hash'], $corrected['production_binding']['binding_hash']);

        $corrected['production_binding']['entries'][0]['corrections'] = ['title' => 'Another title'];
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('binding');
        app(HistoricProcessingResultBundle::class)->validate($this->rehash($corrected));
    }

    #[Test]
    #[TestWith([0])]
    #[TestWith([1])]
    public function a_create_whose_slug_belongs_to_a_different_production_sermon_gets_a_free_deterministic_slug(int $extraOccupants): void
    {
        $occupants = [['slug' => 'local-address', 'date' => '2017-09-24', 'service' => 'evening']];
        if ($extraOccupants === 1) {
            $occupants[] = ['slug' => 'local-address-1', 'date' => '2014-11-09', 'service' => 'evening'];
        }
        [$target, $bundle] = $this->fixture(null, [], $occupants);
        $expected = $extraOccupants === 1 ? 'local-address-2' : 'local-address-1';
        $bound = $this->bind($this->asLaterDate($bundle), null);
        $again = $this->bind($this->asLaterDate($bundle), null);

        $entry = $bound['production_binding']['entries'][0];
        $this->assertSame($expected, $entry['slug_allocation']['allocated_slug']);
        $this->assertSame('local-address', $entry['slug_allocation']['source_slug']);
        $this->assertSame($bound['production_binding']['binding_hash'], $again['production_binding']['binding_hash']);
        $this->assertSame($expected, $bound['services'][0]['media_graph']['publications'][0]['slug']);

        $importer = app(HistoricProcessingResultBundleImporter::class);
        $result = $importer->importService($bound, $importer->prepareService($bound)->planHash);
        $this->assertSame($expected, $result['processing_log']->sermon->slug);
        $this->assertSame('local-address', Sermon::query()->where('date', '2017-09-24')->value('slug'));
        $this->assertSame('old.mp3', $target->fresh()->audio_file_path);
        $second = $importer->prepareService($bound);
        $this->assertSame('already_present', $second->classification, $second->reason);
    }

    #[Test]
    public function an_allocated_slug_that_is_taken_by_apply_time_is_refused(): void
    {
        [, $bundle] = $this->fixture(null, [], [['slug' => 'local-address', 'date' => '2017-09-24', 'service' => 'evening']]);
        $bound = $this->bind($this->asLaterDate($bundle), null);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $plan = $importer->prepareService($bound);
        Sermon::factory()->create(['slug' => 'local-address-1', 'date' => '2001-01-01']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('slug already belongs');
        $importer->importService($bound, $plan->planHash);
    }

    #[Test]
    public function a_tampered_slug_allocation_is_refused(): void
    {
        [, $bundle] = $this->fixture(null, [], [['slug' => 'local-address', 'date' => '2017-09-24', 'service' => 'evening']]);
        $bound = $this->bind($this->asLaterDate($bundle), null);
        $bound['production_binding']['entries'][0]['slug_allocation']['allocated_slug'] = 'local-address-9';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('binding');
        app(HistoricProcessingResultBundle::class)->validate($this->rehash($bound));
    }

    /**
     * Review finding 4 (233/235): staging retyped 233 as the section's partner talk and kept its
     * slug; production holds both rows under other primary keys. The binding carries a census-
     * verified target for the section, so both rows are replaced in place and keep their URLs.
     */
    #[Test]
    public function a_section_target_replaces_the_partner_talk_in_place_beside_the_main_sermon(): void
    {
        [$main, $partner, $bundle, $sectionKey] = $this->partnerTalkFixture();

        $bound = app(ProductionSermonBinding::class)->bind($bundle, $this->folder.'/census.jsonl', [
            ['processing_key' => 'approved-run', 'target_sermon_id' => $main->id, 'section_targets' => [$sectionKey => $partner->id]],
        ]);
        Bus::fake();
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $plan = $importer->prepareService($bound);
        $this->assertSame('create', $plan->classification, $plan->reason);
        $result = $importer->importService($bound, $plan->planHash);

        $this->assertDatabaseCount('sermons', 2);
        $this->assertSame($main->id, $result['processing_log']->sermon_id);
        $main->refresh();
        $partner->refresh();
        $this->assertSame('production-main-address', $main->slug);
        $this->assertSame('partner-talk-address', $partner->slug);
        $this->assertSame('partner_update', $partner->content_type->value, 'The staging retype is applied.');
        $this->assertSame('approved-run', $partner->livestream_processing_id);
        $this->assertSame('approved partner audio', Storage::disk('historic_quarantine')->get($partner->audio_file_path));
        $this->assertSame('old partner audio', Storage::disk('binding_old')->get('old-partner.mp3'));
        $this->assertCount(1, $partner->getAttribute('media_replacement_history'));
        $this->assertSame($partner->id, ServiceSection::query()->where('media_processing_log_id', $result['processing_log']->id)->whereNotNull('published_sermon_id')->value('published_sermon_id'));

        $secondPlan = $importer->prepareService($bound);
        $this->assertSame('already_present', $secondPlan->classification, $secondPlan->reason);
    }

    #[Test]
    public function a_partner_talk_whose_slug_production_holds_must_be_given_a_section_target(): void
    {
        [$main, , $bundle] = $this->partnerTalkFixture();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('enumerate its section target');

        app(ProductionSermonBinding::class)->bind($bundle, $this->folder.'/census.jsonl', [
            ['processing_key' => 'approved-run', 'target_sermon_id' => $main->id],
        ]);
    }

    /**
     * Review blocker 1 (R2): a staging run that heard no recording brings no audio. Bound over a
     * production sermon whose audio has bytes, it would withdraw that audio, and nothing at the
     * destination judged those bytes. The binding refuses it before any production row is written.
     */
    #[Test]
    public function a_silent_publication_cannot_withdraw_production_audio_it_never_judged(): void
    {
        [$target, $bundle] = $this->silentFixture([hash('sha256', 'a different archive copy')], 9241);

        $refusal = null;

        try {
            $this->bind($bundle, $target->id);
        } catch (RuntimeException $exception) {
            $refusal = $exception->getMessage();
        }

        $this->assertNotNull($refusal, 'A silent publication was bound over playable production audio.');
        $this->assertStringContainsString('playable production audio', $refusal);
        $target->refresh();
        $this->assertSame('old.mp3', $target->audio_file_path);
        $this->assertSame('production-public-address', $target->slug);
        $this->assertNull($target->getAttribute('media_replacement_history'));
        $this->assertSame('old audio', Storage::disk('binding_old')->get('old.mp3'));
    }

    /**
     * Where production's audio is byte for byte a source the run judged silent, the verdict is about
     * those very bytes, so the record is kept and the media withdrawn (R2).
     */
    #[Test]
    public function a_silent_publication_replaces_production_audio_that_is_its_own_judged_source(): void
    {
        [$target, $bundle] = $this->silentFixture([hash('sha256', 'old audio')]);

        $bound = $this->bind($bundle, $target->id);
        Bus::fake();
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);

        $target->refresh();
        $this->assertNull($target->audio_file_path);
        $this->assertSame('no_recording', $target->recording_availability?->value);
        $this->assertSame('old.mp3', $target->media_replacement_history[0]['previous_row']['audio_file_path']);
    }

    /** A row with a video and no audio is just as playable, and just as unjudged. */
    #[Test]
    public function a_silent_publication_cannot_withdraw_production_video_it_never_judged(): void
    {
        Storage::disk('binding_old')->put('old.mp4', 'old video');
        [$target, $bundle] = $this->silentFixture([hash('sha256', 'a different archive copy')], null, [
            'audio_file_path' => null, 'video_file_path' => 'old.mp4',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('playable production video');

        $this->bind($bundle, $target->id);
    }

    /** Production audio that is already missing is not a playable recording to protect. */
    #[Test]
    public function a_silent_publication_may_replace_production_audio_that_is_missing(): void
    {
        [$target, $bundle] = $this->silentFixture([hash('sha256', 'a different archive copy')], null, ['audio_file_path' => 'gone.mp3']);

        $bound = $this->bind($bundle, $target->id);

        $this->assertSame($target->id, $bound['production_binding']['entries'][0]['target_sermon_id']);
    }

    /**
     * Review blocker 2: a run that joined two published parts absorbs the second. The mapping names
     * the production row it absorbs, checked against the census like any target, and the import
     * records it on the survivor, which is what release later checks its signed redirects against.
     */
    #[Test]
    public function an_absorbed_part_is_bound_to_its_census_row_and_recorded_on_the_survivor(): void
    {
        [$target, $bundle] = $this->fixture(9142, [], [$this->sideB(9143)], $this->absorbedOne());

        $bound = $this->bindWith($bundle, ['processing_key' => 'approved-run', 'target_sermon_id' => $target->id, 'absorbed_targets' => [9143]]);
        Bus::fake();
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);

        $history = $target->fresh()->getAttribute('media_replacement_history');
        $this->assertSame([9143], $history[array_key_last($history)]['absorbed_sermon_ids']);
        $this->assertSame('published', Sermon::query()->find(9143)?->publication_state->value, 'Import absorbs nothing; release does.');
    }

    /**
     * @return iterable<string, array{list<int>, string}>
     */
    public static function badAbsorbedTargets(): iterable
    {
        yield 'omitted' => [[], 'absorbed'];
        yield 'one too many' => [[9143, 9144], 'absorbed'];
        yield 'another occasion' => [[9145], 'absorbed'];
        yield 'the survivor itself' => [[9142], 'Doubly mapped'];
        yield 'absent from the census' => [[9999], 'absorbed'];
    }

    /**
     * @param  list<int>  $absorbed
     */
    #[Test]
    #[DataProvider('badAbsorbedTargets')]
    public function a_mapping_must_name_exactly_the_absorbed_rows_of_the_same_occasion(array $absorbed, string $message): void
    {
        [$target, $bundle] = $this->fixture(9142, [], [
            $this->sideB(9143), $this->sideB(9144, 'side-b-again'), $this->sideB(9145, 'other-day', '2026-08-09'),
        ], $this->absorbedOne());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        $this->bindWith($bundle, ['processing_key' => 'approved-run', 'target_sermon_id' => $target->id, 'absorbed_targets' => $absorbed]);
    }

    #[Test]
    public function a_run_that_absorbed_nothing_may_not_name_an_absorbed_row(): void
    {
        [$target, $bundle] = $this->fixture(9142, [], [$this->sideB(9143)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('absorbed');

        $this->bindWith($bundle, ['processing_key' => 'approved-run', 'target_sermon_id' => $target->id, 'absorbed_targets' => [9143]]);
    }

    #[Test]
    public function absorbed_targets_are_covered_by_the_binding_hash(): void
    {
        [$target, $bundle] = $this->fixture(9142, [], [$this->sideB(9143), $this->sideB(9144, 'side-b-again')], $this->absorbedOne());
        $bound = $this->bindWith($bundle, ['processing_key' => 'approved-run', 'target_sermon_id' => $target->id, 'absorbed_targets' => [9143]]);
        $bound['production_binding']['entries'][0]['absorbed_targets'][0]['target_sermon_id'] = 9144;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('binding hash');

        app(HistoricProcessingResultBundle::class)->validate($this->rehash($bound));
    }

    /** @return array<string, mixed> */
    private function absorbedOne(): array
    {
        return ['sermon_binding' => ['main_sermon_id' => 1, 'absorbed_sermon_ids' => [2], 'linked_section_sermon_ids' => [], 'rule' => 'ordered_join']];
    }

    /** @return array<string, mixed> */
    private function sideB(int $id, string $slug = 'side-b-continued', string $date = '2026-08-02'): array
    {
        return [
            'id' => $id, 'slug' => $slug, 'date' => $date, 'service' => 'morning', 'reference' => null,
            'publication_state' => 'published', 'audio_file_path' => null, 'video_file_path' => null,
            'transcript_file_path' => null, 'thumbnail_file_path' => null, 'asset_disk' => 'binding_old',
        ];
    }

    /**
     * @param  array<string, mixed>  $bundle
     * @param  array<string, mixed>  $mapping
     * @return array<string, mixed>
     */
    private function bindWith(array $bundle, array $mapping): array
    {
        return app(ProductionSermonBinding::class)->bind($bundle, $this->folder.'/census.jsonl', [$mapping]);
    }

    /**
     * @param  list<string>  $sourceHashes
     * @param  array<string, mixed>  $targetOverrides
     * @return array{Sermon, array<string, mixed>}
     */
    private function silentFixture(array $sourceHashes, ?int $targetId = null, array $targetOverrides = []): array
    {
        $source = Sermon::factory()->create([
            'title' => 'Approved local title', 'slug' => 'local-address', 'date' => '2026-08-02', 'service' => 'morning',
            'reference' => null, 'preacher' => 'Unknown', 'preacher_id' => null,
            'audio_file_path' => null, 'video_file_path' => null, 'transcript_file_path' => null, 'thumbnail_file_path' => null,
            'recording_availability' => 'no_recording',
        ]);
        $run = MediaProcessingLog::factory()->audio()->completed()->create([
            'processing_id' => 'approved-run', 'sermon_id' => $source->id, 'file_hash' => str_repeat('e', 64),
            'audio_file_path' => null, 'video_file_path' => null, 'transcript_file_path' => null, 'church_service_id' => null,
            'processing_metadata' => [
                'service_artifacts' => [],
                'historic_import' => ['sources' => array_map(static fn (string $sha): array => ['sha256' => $sha, 'size' => 9], $sourceHashes)],
            ],
        ]);
        $graph = app(HistoricProcessingResultInventory::class)->build($run);
        $source->deleteQuietly();
        $run->deleteQuietly();
        $target = Sermon::factory()->create([
            ...($targetId === null ? [] : ['id' => $targetId]),
            'slug' => 'production-public-address', 'date' => '2026-08-02', 'service' => 'morning', 'reference' => null,
            'audio_file_path' => 'old.mp3', 'video_file_path' => null, 'transcript_file_path' => null,
            'thumbnail_file_path' => null, 'asset_disk' => 'binding_old',
            ...$targetOverrides,
        ]);
        Storage::disk('binding_old')->put('old.mp3', 'old audio');
        app(ProductionCensusExporter::class)->export($this->folder.'/census.jsonl', false);
        $bundle = app(HistoricProcessingResultBundle::class)->make(str_repeat('a', 64), ['version' => 1], [[
            'date' => '2026-08-02', 'service' => 'morning',
            'source_manifest_hash' => str_repeat('b', 64), 'evidence_set_hash' => str_repeat('c', 64),
            'pre_review_hash' => str_repeat('d', 64), 'media_graph' => $graph,
            'livestream_source_revision' => [], 'assets' => [],
        ]]);

        return [$target, $bundle];
    }

    /** @return array{Sermon, Sermon, array<string, mixed>, string} */
    private function partnerTalkFixture(): array
    {
        $localMain = Sermon::factory()->create([
            'slug' => 'local-main-address', 'date' => '2026-08-02', 'service' => 'morning', 'content_type' => 'sermon',
            'reference' => null, 'preacher' => 'Unknown', 'preacher_id' => null,
            'audio_file_path' => 'approved.mp3', 'video_file_path' => null, 'transcript_file_path' => null, 'thumbnail_file_path' => null,
        ]);
        $localPartner = Sermon::factory()->create([
            'slug' => 'partner-talk-address', 'date' => '2026-08-02', 'service' => 'morning', 'content_type' => 'partner_update',
            'reference' => null, 'preacher' => 'Unknown', 'preacher_id' => null,
            'audio_file_path' => 'partner.mp3', 'video_file_path' => null, 'transcript_file_path' => null, 'thumbnail_file_path' => null,
        ]);
        $run = MediaProcessingLog::factory()->livestream()->completed()->create([
            'processing_id' => 'approved-run', 'sermon_id' => $localMain->id, 'file_hash' => str_repeat('e', 64),
            'audio_file_path' => null, 'video_file_path' => null, 'transcript_file_path' => null,
            'processing_metadata' => ['service_artifacts' => []], 'church_service_id' => null,
        ]);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id, 'section_type' => 'short_talk', 'section_order' => 1,
            'published_sermon_id' => $localPartner->id, 'needs_manual_review' => false, 'source_segment_ids' => [],
        ]);
        $graph = app(HistoricProcessingResultInventory::class)->build($run);
        $sectionKey = collect($graph['publications'])->whereNotNull('section_key')->value('section_key');
        $section->deleteQuietly();
        $localPartner->deleteQuietly();
        $localMain->deleteQuietly();
        $run->deleteQuietly();

        // Production: both rows, under primary keys staging never used.
        $partner = Sermon::factory()->create([
            'id' => 9233, 'slug' => 'partner-talk-address', 'date' => '2026-08-02', 'service' => 'morning', 'content_type' => 'sermon',
            'reference' => null, 'audio_file_path' => 'old-partner.mp3', 'video_file_path' => null,
            'transcript_file_path' => null, 'thumbnail_file_path' => null, 'asset_disk' => 'binding_old',
        ]);
        $main = Sermon::factory()->create([
            'id' => 9235, 'slug' => 'production-main-address', 'date' => '2026-08-02', 'service' => 'morning', 'content_type' => 'sermon',
            'reference' => null, 'audio_file_path' => 'old-main.mp3', 'video_file_path' => null,
            'transcript_file_path' => null, 'thumbnail_file_path' => null, 'asset_disk' => 'binding_old',
        ]);
        Storage::disk('binding_old')->put('old-partner.mp3', 'old partner audio');
        Storage::disk('binding_old')->put('old-main.mp3', 'old main audio');
        Storage::disk('historic_staging')->put('approved.mp3', 'approved audio');
        Storage::disk('historic_staging')->put('partner.mp3', 'approved partner audio');
        Storage::disk('historic_staging')->put('partner.mp4', 'approved partner video');
        app(ProductionCensusExporter::class)->export($this->folder.'/census.jsonl', false);
        $bundle = app(HistoricProcessingResultBundle::class)->make(str_repeat('a', 64), ['version' => 1], [[
            'date' => '2026-08-02', 'service' => 'morning',
            'source_manifest_hash' => str_repeat('b', 64), 'evidence_set_hash' => str_repeat('c', 64),
            'pre_review_hash' => str_repeat('d', 64), 'media_graph' => $graph,
            'livestream_source_revision' => [], 'assets' => [
                ['path' => 'approved.mp3', 'size' => 14, 'sha256' => hash('sha256', 'approved audio'), 'kind' => 'audio', 'roles' => ['publication:main:audio_file_path']],
                ['path' => 'partner.mp3', 'size' => 22, 'sha256' => hash('sha256', 'approved partner audio'), 'kind' => 'audio', 'roles' => [
                    "publication:{$sectionKey}:partner_update:audio_file_path", "section:{$sectionKey}:extracted_audio_path",
                ]],
                ['path' => 'partner.mp4', 'size' => 22, 'sha256' => hash('sha256', 'approved partner video'), 'kind' => 'video', 'roles' => ["section:{$sectionKey}:extracted_video_path"]],
            ],
        ]]);

        return [$main, $partner, $bundle, (string) $sectionKey];
    }

    /** @param array<string, mixed> $bundle @return array<string, mixed> */
    private function asLaterDate(array $bundle): array
    {
        $bundle['services'][0]['date'] = '2026-08-09';
        $bundle['services'][0]['media_graph']['publications'][0]['date'] = '2026-08-09';
        $bundle['services'][0]['media_graph']['logical_hash'] = app(HistoricProcessingResultInventory::class)->logicalHash($bundle['services'][0]['media_graph']);

        return $this->rehash($bundle);
    }

    /** @param array<string, mixed> $bundle @return array<string, mixed> */
    private function asEveningService(array $bundle): array
    {
        $bundle['services'][0]['service'] = 'evening';
        $bundle['services'][0]['media_graph']['publications'][0]['service'] = 'evening';
        $bundle['services'][0]['media_graph']['logical_hash'] = app(HistoricProcessingResultInventory::class)->logicalHash($bundle['services'][0]['media_graph']);

        return $this->rehash($bundle);
    }

    /**
     * @param  array<string, mixed>  $targetOverrides
     * @param  list<array<string, mixed>>  $occupants
     * @param  array<string, mixed>  $runMetadata
     * @return array{Sermon, array<string, mixed>}
     */
    private function fixture(?int $targetId = null, array $targetOverrides = [], array $occupants = [], array $runMetadata = [], array $localOverrides = []): array
    {
        $bundle = $this->localBundle($localOverrides, $runMetadata);
        $target = Sermon::factory()->create([
            ...($targetId === null ? [] : ['id' => $targetId]),
            'slug' => 'production-public-address', 'date' => '2026-08-02', 'service' => 'morning',
            'title_provenance' => 'curated',
            'reference' => null,
            'audio_file_path' => 'old.mp3', 'video_file_path' => 'old.mp4',
            'transcript_file_path' => null, 'thumbnail_file_path' => null, 'asset_disk' => 'binding_old',
            ...$targetOverrides,
        ]);
        foreach ($occupants as $occupant) {
            Sermon::factory()->create($occupant);
        }
        Storage::disk('binding_old')->put('old.mp3', 'old audio');
        $target->scriptureFilters()->firstOrCreate(['bible_book' => 'Romans', 'bible_chapter' => 8]);
        Storage::disk('binding_old')->put('old.mp4', 'old video');
        app(ProductionCensusExporter::class)->export($this->folder.'/census.jsonl', false);

        return [$target, $bundle];
    }

    /**
     * The approved bundle of one local run, which leaves no local rows behind.
     *
     * @param  array<string, mixed>  $localOverrides
     * @param  array<string, mixed>  $runMetadata
     * @return array<string, mixed>
     */
    private function localBundle(array $localOverrides = [], array $runMetadata = [], string $processingKey = 'approved-run', ?string $fileHash = null): array
    {
        $source = Sermon::factory()->create([
            'title' => 'Approved local title', 'summary' => 'Approved local summary',
            'slug' => 'local-address', 'date' => '2026-08-02', 'service' => 'morning',
            'reference' => null, 'preacher' => 'Unknown', 'preacher_id' => null,
            'audio_file_path' => 'approved.mp3', 'video_file_path' => null,
            'transcript_file_path' => null, 'thumbnail_file_path' => null,
            ...$localOverrides,
        ]);
        $run = MediaProcessingLog::factory()->livestream()->completed()->create([
            'processing_id' => $processingKey, 'sermon_id' => $source->id,
            'file_hash' => $fileHash ?? str_repeat('e', 64),
            'audio_file_path' => null, 'video_file_path' => null, 'transcript_file_path' => null,
            'processing_metadata' => ['service_artifacts' => [], ...$runMetadata], 'church_service_id' => null,
        ]);
        $graph = app(HistoricProcessingResultInventory::class)->build($run);
        $source->deleteQuietly();
        $run->deleteQuietly();
        Storage::disk('historic_staging')->put('approved.mp3', 'approved audio');

        return app(HistoricProcessingResultBundle::class)->make(str_repeat('a', 64), ['version' => 1], [[
            'date' => '2026-08-02', 'service' => 'morning',
            'source_manifest_hash' => str_repeat('b', 64), 'evidence_set_hash' => str_repeat('c', 64),
            'pre_review_hash' => str_repeat('d', 64), 'media_graph' => $graph,
            'livestream_source_revision' => [], 'assets' => [[
                'path' => 'approved.mp3', 'size' => 14, 'sha256' => hash('sha256', 'approved audio'),
                'kind' => 'audio', 'roles' => ['publication:main:audio_file_path'],
            ]],
        ]]);
    }

    /**
     * @param  array<string, mixed>  $structure
     * @return array<string, mixed>
     */
    private function sermonlessBundle(array $structure): array
    {
        $run = MediaProcessingLog::factory()->livestream()->completed()->create([
            'processing_id' => 'approved-run', 'sermon_id' => null, 'file_hash' => str_repeat('e', 64),
            'audio_file_path' => null, 'video_file_path' => null, 'transcript_file_path' => null,
            'processing_metadata' => ['service_artifacts' => [], 'service_structure' => $structure], 'church_service_id' => null,
        ]);
        $graph = app(HistoricProcessingResultInventory::class)->build($run);
        $run->deleteQuietly();

        return app(HistoricProcessingResultBundle::class)->make(str_repeat('a', 64), ['version' => 1], [[
            'date' => '2026-08-02', 'service' => 'morning',
            'source_manifest_hash' => str_repeat('b', 64), 'evidence_set_hash' => str_repeat('c', 64),
            'pre_review_hash' => str_repeat('d', 64), 'media_graph' => $graph,
            'livestream_source_revision' => [], 'assets' => [],
        ]]);
    }

    /** @param array<string, mixed> $bundle @param array<string, mixed> $corrections @return array<string, mixed> */
    private function bind(array $bundle, ?int $target, array $corrections = []): array
    {
        return app(ProductionSermonBinding::class)->bind($bundle, $this->folder.'/census.jsonl', [
            ['processing_key' => 'approved-run', 'target_sermon_id' => $target]
            + ($corrections === [] ? [] : ['corrections' => $corrections]),
        ]);
    }

    /**
     * A pipeline-made production row after its bound replacement, with the binding entry that replaced it.
     *
     * @param  array<string, mixed>  $production
     * @param  array<string, mixed>  $local
     * @return array{Sermon, array<string, mixed>}
     */
    private function replacedRow(array $production, array $local = []): array
    {
        $passage = ScripturePassage::factory()->create(['normalized_reference' => 'Romans 8:1-11']);
        $preacher = Preacher::factory()->create(['name' => 'Production Preacher']);
        [$target, $bundle] = $this->fixture(null, [
            'source_type' => 'livestream', 'preacher' => 'Production Preacher', 'preacher_id' => $preacher->id,
            'scripture_passage_id' => ($production['reference'] ?? null) === null ? null : $passage->id, ...$production,
        ], localOverrides: ['preacher' => 'Visiting Speaker', 'preacher_source' => 'default', ...$local]);
        $bound = $this->bind($bundle, $target->id);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $importer->importService($bound, $importer->prepareService($bound)->planHash);
        $entry = app(ProductionSermonBinding::class)->forService($bound, 0);
        $this->assertIsArray($entry);

        return [$target->refresh(), $entry];
    }

    /** The census again, after the production row changed. */
    private function recordCensusAgain(): void
    {
        unlink($this->folder.'/census.jsonl');
        app(ProductionCensusExporter::class)->export($this->folder.'/census.jsonl', false);
    }

    /** @return list<array{string, int}> */
    private function filters(Sermon $sermon): array
    {
        return $sermon->scriptureFilters()->get()
            ->map(static fn ($filter): array => [$filter->bible_book, $filter->bible_chapter])->all();
    }

    /** @param array<string, mixed> $bundle @param array<string, mixed> $fields @return array<string, mixed> */
    private function withPublication(array $bundle, array $fields): array
    {
        $graph = &$bundle['services'][0]['media_graph'];
        $graph['publications'][0] = [...$graph['publications'][0], ...$fields];
        $graph['logical_hash'] = app(HistoricProcessingResultInventory::class)->logicalHash($graph);

        return $this->rehash($bundle);
    }

    /** @param array<string, mixed> $bundle @return array<string, mixed> */
    private function rehash(array $bundle): array
    {
        $bundle['bundle_hash'] = CanonicalJson::hash(array_diff_key($bundle, ['bundle_hash' => true]));

        return $bundle;
    }
}
