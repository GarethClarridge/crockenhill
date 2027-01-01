<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Enums\ChurchServiceEvidenceKind;
use App\Enums\ChurchServiceSource;
use App\Enums\ServiceSectionType;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\ChurchServiceItemAssertion;
use App\Models\ChurchServiceSourceRecord;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Services\ChurchService\Structure\EnsembleReviewGate;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EnsembleReviewGateTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function run_964s_validator_derived_micro_section_flag_does_not_refuse_a_projected_composition(): void
    {
        $metadata = $this->projectionMetadata();
        $metadata['service_structure']['sections'][0]['review_flags'] = ['structure_micro_section'];
        $log = MediaProcessingLog::factory()->livestream()->create(['processing_metadata' => $metadata]);

        $this->assertNull(app(EnsembleReviewGate::class)->projectionRefusal($log));
    }

    /**
     * G7 finding B (canary 163, 11-30; main 18430): an open question flags the section it concerns,
     * and the run gate holds an output only when the question concerns it ({@see EnsembleReviewGate::requiresReview()}
     * with the plan's spans; publication candidates skip a flagged section). A current projection
     * already carries every answer, so the flag alone does not refuse a re-cut; an answer the
     * sections have not taken still does.
     */
    #[Test]
    public function an_open_question_on_a_current_projection_does_not_refuse_a_re_cut(): void
    {
        $metadata = $this->projectionMetadata();
        $log = MediaProcessingLog::factory()->livestream()->create(['processing_metadata' => $metadata]);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id, 'church_service_item_id' => null, 'section_order' => 1,
            'section_type' => ServiceSectionType::Other, 'title' => 'Introduction to the closing song',
            'start_time' => 4150.26, 'end_time' => 4169.78,
            'metadata' => ['review_flags' => [ServiceStructureValidator::FLAG_ENSEMBLE_DISAGREES]],
        ]);
        $gate = app(EnsembleReviewGate::class);

        $this->assertNull($gate->projectionRefusal($log->fresh()));

        $metadata['service_structure_ensemble'][0]['composition']['sections_synced'] = false;
        $log->forceFill(['processing_metadata' => $metadata])->save();
        $this->assertStringContainsString('historic-import:rerun-recompose', $gate->projectionRefusal($log->fresh()) ?? '');
    }

    #[Test]
    public function matching_content_without_recorded_projection_provenance_is_refused(): void
    {
        $metadata = $this->projectionMetadata();
        unset($metadata['service_structure_projection']);
        $log = MediaProcessingLog::factory()->livestream()->create(['processing_metadata' => $metadata]);

        $this->assertStringContainsString('historic-import:rerun-recompose', app(EnsembleReviewGate::class)->projectionRefusal($log) ?? '');
    }

    #[Test]
    public function a_projected_run_reanswered_with_the_same_content_is_refused_until_reprojected(): void
    {
        $metadata = $this->projectionMetadata();
        $log = MediaProcessingLog::factory()->livestream()->create(['processing_metadata' => $metadata]);
        $gate = app(EnsembleReviewGate::class);
        $this->assertNull($gate->projectionRefusal($log));

        $metadata['service_structure_ensemble_rulings'][0]['revision'] = 2;
        $log->forceFill(['processing_metadata' => $metadata])->save();
        $this->assertStringContainsString('historic-import:rerun-recompose', $gate->projectionRefusal($log->fresh()) ?? '');

        $metadata['service_structure_projection']['composition_rulings_sha256'] = $this->projectionHash($metadata);
        $log->forceFill(['processing_metadata' => $metadata])->save();
        $this->assertNull($gate->projectionRefusal($log->fresh()));

        $metadata['service_structure_ensemble'][0]['attempt_id'] = 'new-attempt';
        $log->forceFill(['processing_metadata' => $metadata])->save();
        $this->assertNotNull($gate->projectionRefusal($log->fresh()));
    }

    /**
     * Run 1340 (2026-10-18): its composition held a snap delta of -5.684341886080803e-14. MySQL
     * prints that double with 16 significant digits and it reads back as …804e-14, so a projection
     * stamped from the composition as written never matched the composition as read, and the run
     * refused every cut. A stamp must survive the database round trip.
     */
    #[Test]
    public function a_projection_stamped_from_unsaved_metadata_survives_the_database_round_trip(): void
    {
        $structure = ['sections' => [[
            'type' => 'bible_reading', 'title' => 'Matthew 5', 'start_time' => 1777.2, 'end_time' => 1834.2,
            'snap_deltas' => ['start' => -5.684341886080803e-14, 'end' => 0], 'review_flags' => [],
        ]]];
        $metadata = [
            'service_structure' => $structure,
            'service_structure_ensemble' => [['attempt_id' => '1340-banked-attempt', 'composition' => ['structure' => $structure]]],
        ];
        $gate = app(EnsembleReviewGate::class);
        $metadata['service_structure_projection'] = $gate->projectionProvenance($metadata);
        $log = MediaProcessingLog::factory()->livestream()->create(['processing_metadata' => $metadata]);

        $this->assertNull($gate->projectionRefusal($log->fresh()));
    }

    /** @return array<string, mixed> */
    private function projectionMetadata(): array
    {
        $structure = ['sections' => [[
            'type' => 'prayer', 'title' => 'Prayer for Families',
            'start_time' => 1166.0, 'end_time' => 1167.21, 'review_flags' => [],
        ]]];
        $metadata = [
            'service_structure' => $structure,
            'service_structure_ensemble' => [[
                'attempt_id' => '964-banked-attempt',
                'composition' => ['structure' => $structure, 'sections_synced' => true],
            ]],
            'service_structure_ensemble_rulings' => [['ruling_key' => 'short-talk-end', 'revision' => 1, 'resolution' => ['end_time' => 1166.0]]],
        ];
        $metadata['service_structure_projection'] = ['attempt_id' => '964-banked-attempt', 'composition_rulings_sha256' => $this->projectionHash($metadata)];

        return $metadata;
    }

    /** @param array<string, mixed> $metadata */
    private function projectionHash(array $metadata): string
    {
        return hash('sha256', json_encode(Arr::sortRecursive([
            'composition' => $metadata['service_structure_ensemble'][0]['composition'],
            'rulings' => $metadata['service_structure_ensemble_rulings'],
        ]), JSON_THROW_ON_ERROR));
    }

    /**
     * Canary 13 (1012, 1286, 1292): a run's own projection reorders the order of service into the
     * order the recording follows, after its ensemble bundle is banked. Order is not evidence the
     * bundle depends on (operator, 2026-10-07): the same items with the same content stay current.
     */
    #[Test]
    public function projection_renumbering_and_reordering_preserve_input_but_content_and_membership_changes_do_not(): void
    {
        Config::set('media-processing.storage.service_artifact_disk', 'local');
        Storage::fake('local');
        $service = ChurchService::factory()->create();
        $first = ChurchServiceItem::factory()->for($service)->bible()->create([
            'position' => 9,
            'title' => 'Acts 17:22-31',
            'metadata' => null,
        ]);
        $second = ChurchServiceItem::factory()->for($service)->create([
            'position' => 10,
            'title' => 'Reading 2',
            'metadata' => null,
        ]);
        $log = MediaProcessingLog::factory()->livestream()->create(['church_service_id' => $service->id]);
        $inputPath = 'service-transcripts/renumbered-oos.input.json';
        $input = json_encode([
            'source' => [
                'church_service_id' => $service->id,
                'transcript_path' => null,
                'audio_timeline_path' => null,
                'rms_log_path' => null,
                'transcript_hash' => null,
                'audio_timeline_hash' => null,
                'rms_log_hash' => null,
            ],
            'validation_context' => ['recording_omits_songs' => false],
            'oos_items' => [
                ['id' => $first->id, 'position' => 9, 'type' => 'bible_reading', 'title' => 'Acts 17:22-31', 'song_id' => null],
                ['id' => $second->id, 'position' => 10, 'type' => 'other', 'title' => 'Reading 2', 'song_id' => null],
            ],
        ], JSON_THROW_ON_ERROR);
        Storage::disk('local')->put($inputPath, $input);
        $evidence = ['artifact_disk' => 'local', 'input_path' => $inputPath, 'input_hash' => hash('sha256', $input)];
        $gate = app(EnsembleReviewGate::class);
        $this->assertTrue($gate->inputIsCurrent($log, $evidence));

        $snapshot = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($gate->snapshotIsCurrent($log, [...$snapshot, 'family_slot_id' => $first->id]));
        $this->assertTrue($gate->snapshotIsCurrent($log, [...$snapshot, 'family_slot_id' => null]));

        $first->update(['position' => 11]);
        $second->update(['position' => 12]);
        $this->assertTrue($gate->inputIsCurrent($log, $evidence));

        $first->update(['position' => 13]);
        $this->assertTrue($gate->inputIsCurrent($log, $evidence), 'the reading moved after the second item');
        $first->update(['position' => 11, 'title' => 'A different passage']);
        $this->assertFalse($gate->inputIsCurrent($log, $evidence));
        $first->update(['title' => 'Acts 17:22-31']);
        $this->assertTrue($gate->inputIsCurrent($log, $evidence));
        $second->delete();
        $this->assertFalse($gate->inputIsCurrent($log, $evidence));
        ChurchServiceItem::factory()->for($service)->create(['position' => 12, 'title' => 'Reading 2', 'metadata' => null]);
        $this->assertFalse($gate->inputIsCurrent($log, $evidence));
    }

    /**
     * 32791 (2026-12-25): the run's own processing renamed the linked song "Rejoice" to "Rejoice in
     * the Lord, now and always" after its bundle was banked, so its question could not be answered.
     * The link says which song an item is; its title is evidence only where there is no link.
     */
    #[Test]
    public function a_new_title_for_the_same_linked_song_does_not_make_the_input_stale(): void
    {
        Config::set('media-processing.storage.service_artifact_disk', 'local');
        Storage::fake('local');
        $service = ChurchService::factory()->create();
        $song = Song::factory()->create(['title' => 'Rejoice']);
        $otherSong = Song::factory()->create(['title' => 'Rejoice, the Lord is King']);
        $item = ChurchServiceItem::factory()->for($service)->create([
            'position' => 1,
            'type' => 'songs',
            'section_type' => 'song',
            'title' => 'Rejoice',
            'song_id' => $song->id,
            'metadata' => null,
        ]);
        $log = MediaProcessingLog::factory()->livestream()->create(['church_service_id' => $service->id]);
        $inputPath = 'service-transcripts/renamed-song.input.json';
        $input = json_encode([
            'source' => [
                'church_service_id' => $service->id,
                'transcript_path' => null,
                'audio_timeline_path' => null,
                'rms_log_path' => null,
                'transcript_hash' => null,
                'audio_timeline_hash' => null,
                'rms_log_hash' => null,
            ],
            'validation_context' => ['recording_omits_songs' => false],
            'oos_items' => [
                ['id' => $item->id, 'position' => 1, 'type' => 'song', 'title' => 'Rejoice', 'song_id' => $song->id],
            ],
        ], JSON_THROW_ON_ERROR);
        Storage::disk('local')->put($inputPath, $input);
        $evidence = ['artifact_disk' => 'local', 'input_path' => $inputPath, 'input_hash' => hash('sha256', $input)];
        $gate = app(EnsembleReviewGate::class);
        $this->assertTrue($gate->inputIsCurrent($log, $evidence));

        ChurchServiceItem::query()->whereKey($item->id)->update(['title' => 'Rejoice in the Lord, now and always']);
        $this->assertTrue($gate->inputIsCurrent($log, $evidence));

        ChurchServiceItem::query()->whereKey($item->id)->update(['song_id' => $otherSong->id]);
        $this->assertFalse($gate->inputIsCurrent($log, $evidence), 'a different song is new evidence');

        ChurchServiceItem::query()->whereKey($item->id)->update(['song_id' => null]);
        $this->assertFalse($gate->inputIsCurrent($log, $evidence), 'a lost link is new evidence');
    }

    /**
     * 32823 (2026-12-27): the run read the order of service, then wrote its own section title over the
     * reading's planned one ("Bible Reading: Psalm 96 (just read…)" became "Psalm 96") and refused its
     * own sermon. That title is the run's output; an edited title, or a changed plan, is new evidence.
     */
    #[Test]
    public function a_title_the_run_itself_wrote_on_an_item_does_not_make_its_input_stale(): void
    {
        Config::set('media-processing.storage.service_artifact_disk', 'local');
        Storage::fake('local');
        $planned = 'Bible Reading: Psalm 96 (just read with no introductions to following hymn)';
        $service = ChurchService::factory()->create();
        $log = MediaProcessingLog::factory()->livestream()->create(['church_service_id' => $service->id]);
        $other = MediaProcessingLog::factory()->livestream()->create(['church_service_id' => $service->id]);
        $item = ChurchServiceItem::factory()->for($service)->create([
            'position' => 6,
            'type' => 'bibles',
            'section_type' => 'bible_reading',
            'source' => 'email',
            'title' => $planned,
            'source_title' => $planned,
            'song_id' => null,
            'metadata' => null,
        ]);
        foreach ([$log, $other] as $run) {
            ChurchServiceSourceRecord::factory()->for($service)->create([
                'source' => ChurchServiceSource::Livestream,
                'source_key' => $run->processing_id.'|v1',
            ])->assertions()->create([
                'assertion_key' => '504912',
                'source_position' => 1,
                'evidence_kind' => 'observed',
                'type' => 'bibles',
                'section_type' => 'bible_reading',
                'title' => 'Psalm 96',
                'normalized_title' => 'psalm 96',
            ]);
        }
        $inputPath = 'service-transcripts/projected-title.input.json';
        $input = json_encode([
            'source' => [
                'church_service_id' => $service->id,
                'transcript_path' => null,
                'audio_timeline_path' => null,
                'rms_log_path' => null,
                'transcript_hash' => null,
                'audio_timeline_hash' => null,
                'rms_log_hash' => null,
            ],
            'validation_context' => ['recording_omits_songs' => false],
            'oos_items' => [
                ['id' => $item->id, 'position' => 6, 'type' => 'bible_reading', 'title' => $planned, 'song_id' => null],
            ],
        ], JSON_THROW_ON_ERROR);
        Storage::disk('local')->put($inputPath, $input);
        $evidence = ['artifact_disk' => 'local', 'input_path' => $inputPath, 'input_hash' => hash('sha256', $input)];
        $gate = app(EnsembleReviewGate::class);
        $this->assertTrue($gate->inputIsCurrent($log, $evidence));

        $writtenBy = static fn (MediaProcessingLog $run): array => [
            'title' => 'Psalm 96',
            'livestream_processing_id' => $run->processing_id,
            'metadata' => [
                'livestream_projection' => ['confidence_level' => 'high'],
                'livestream_processing_id' => $run->processing_id,
                'livestream_service_section_id' => 504912,
            ],
        ];
        $item->update($writtenBy($log));
        $this->assertTrue($gate->inputIsCurrent($log, $evidence));

        $item->update(['title' => 'Psalm 97']);
        $this->assertFalse($gate->inputIsCurrent($log, $evidence), 'a title the run did not write is new evidence');

        $item->update([...$writtenBy($log), 'source_title' => 'Bible Reading: Psalm 98']);
        $this->assertFalse($gate->inputIsCurrent($log, $evidence), 'a changed plan is new evidence');

        $item->update([...$writtenBy($other), 'source_title' => $planned]);
        $this->assertFalse($gate->inputIsCurrent($log, $evidence), 'another run\'s title is new evidence');
    }

    /**
     * 890 (2026-10-15): the run's own structure write projected its sections onto the order of
     * service, typing item "Ezekiel" `short_talk` two minutes after the bundle read it as `other`.
     * That type is the bundle's own output, so its questions must stay answerable; the same change
     * by another run, or any other change, is new evidence.
     */
    #[Test]
    public function a_type_the_run_itself_projected_onto_an_item_does_not_make_its_input_stale(): void
    {
        Config::set('media-processing.storage.service_artifact_disk', 'local');
        Storage::fake('local');
        $service = ChurchService::factory()->create();
        $item = ChurchServiceItem::factory()->for($service)->create([
            'position' => 6,
            'type' => 'custom',
            'title' => 'Ezekiel',
            'section_type' => null,
            'metadata' => null,
        ]);
        $log = MediaProcessingLog::factory()->livestream()->create(['church_service_id' => $service->id]);
        $other = MediaProcessingLog::factory()->livestream()->create(['church_service_id' => $service->id]);
        $inputPath = 'service-transcripts/projected-type.input.json';
        $input = json_encode([
            'source' => [
                'church_service_id' => $service->id,
                'transcript_path' => null,
                'audio_timeline_path' => null,
                'rms_log_path' => null,
                'transcript_hash' => null,
                'audio_timeline_hash' => null,
                'rms_log_hash' => null,
            ],
            'validation_context' => ['recording_omits_songs' => false],
            'oos_items' => [
                ['id' => $item->id, 'position' => 6, 'type' => 'other', 'title' => 'Ezekiel', 'song_id' => null],
            ],
        ], JSON_THROW_ON_ERROR);
        Storage::disk('local')->put($inputPath, $input);
        $evidence = ['artifact_disk' => 'local', 'input_path' => $inputPath, 'input_hash' => hash('sha256', $input)];
        $gate = app(EnsembleReviewGate::class);
        $this->assertTrue($gate->inputIsCurrent($log, $evidence));

        $projectedBy = static fn (MediaProcessingLog $run): array => [
            'section_type' => 'short_talk',
            'livestream_processing_id' => $run->processing_id,
            'metadata' => ['livestream_projection' => ['confidence_level' => 'high']],
        ];

        $item->update($projectedBy($log));
        $this->assertTrue($gate->inputIsCurrent($log, $evidence));

        $item->update(['title' => 'Ezekiel 37']);
        $this->assertFalse($gate->inputIsCurrent($log, $evidence), 'only the projected type is the run\'s own');
        $item->update(['title' => 'Ezekiel']);

        $item->update($projectedBy($other));
        $this->assertFalse($gate->inputIsCurrent($log, $evidence));

        $item->update([...$projectedBy($log), 'metadata' => null]);
        $this->assertFalse($gate->inputIsCurrent($log, $evidence), 'a type with no projection record is not the run\'s output');
    }

    /**
     * 537 (2026-12-02): register G19 finalised service 1130 to its runs' structure, so each item's
     * provenance became `manual` although its content is one of our own runs' livestream
     * assertions, the same detected content the bundle read as no order of service. A manual
     * assertion that only restates a livestream assertion is not new evidence; an edited one, one
     * with no livestream assertion behind it, or one corroborated by another source still is.
     */
    #[Test]
    public function a_manual_item_restating_one_of_our_own_runs_livestream_assertions_does_not_make_its_input_stale(): void
    {
        Config::set('media-processing.storage.service_artifact_disk', 'local');
        Storage::fake('local');
        $service = ChurchService::factory()->create();
        $log = MediaProcessingLog::factory()->livestream()->create(['church_service_id' => $service->id]);
        $older = MediaProcessingLog::factory()->livestream()->create(['church_service_id' => $service->id]);
        $record = ChurchServiceSourceRecord::factory()->create([
            'church_service_id' => $service->id,
            'source' => ChurchServiceSource::Livestream,
            'source_key' => $older->processing_id.'|v1',
        ]);
        ChurchServiceItemAssertion::factory()->create([
            'source_record_id' => $record->id,
            'assertion_key' => '363199',
            'evidence_kind' => ChurchServiceEvidenceKind::Observed,
            'type' => 'custom',
            'section_type' => 'sermon',
            'title' => 'Divine Reversals',
            'song_id' => null,
        ]);
        $item = ChurchServiceItem::factory()->for($service)->create([
            'position' => 1,
            'type' => 'custom',
            'section_type' => 'sermon',
            'title' => 'Divine Reversals',
            'song_id' => null,
            'source' => 'manual',
            'livestream_processing_id' => null,
            'metadata' => [
                'livestream_projection' => ['confidence_level' => 'high'],
                'livestream_processing_id' => $older->processing_id,
                'livestream_service_section_id' => 363199,
                'source_assertion_sources' => ['manual'],
            ],
        ]);
        $inputPath = 'service-transcripts/g19-finalised.input.json';
        $input = json_encode([
            'source' => [
                'church_service_id' => $service->id,
                'transcript_path' => null,
                'audio_timeline_path' => null,
                'rms_log_path' => null,
                'transcript_hash' => null,
                'audio_timeline_hash' => null,
                'rms_log_hash' => null,
            ],
            'validation_context' => ['recording_omits_songs' => false],
            'oos_items' => [],
        ], JSON_THROW_ON_ERROR);
        Storage::disk('local')->put($inputPath, $input);
        $evidence = ['artifact_disk' => 'local', 'input_path' => $inputPath, 'input_hash' => hash('sha256', $input)];
        $gate = app(EnsembleReviewGate::class);

        $this->assertTrue($gate->inputIsCurrent($log, $evidence));

        $item->update(['title' => 'Divine Reversals in Ephesians']);
        $this->assertFalse($gate->inputIsCurrent($log, $evidence), 'an edited title is the reviewer\'s evidence');
        $item->update(['title' => 'Divine Reversals']);

        $item->update(['metadata' => [...$item->metadata, 'livestream_service_section_id' => 999999]]);
        $this->assertFalse($gate->inputIsCurrent($log, $evidence), 'no livestream assertion stands behind it');
        $item->update(['metadata' => [...$item->metadata, 'livestream_service_section_id' => 363199]]);
        $this->assertTrue($gate->inputIsCurrent($log, $evidence));

        $item->update(['metadata' => [...$item->metadata, 'source_assertion_sources' => ['email', 'manual']]]);
        $this->assertFalse($gate->inputIsCurrent($log, $evidence), 'an email plan corroborating it is evidence');
    }

    #[Test]
    public function complete_evidence_cannot_authorise_extraction_after_policy_or_artifact_drift(): void
    {
        Config::set('media-processing.storage.service_artifact_disk', 'local');
        Storage::fake('local');
        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        $inputPath = 'service-transcripts/ensemble-gate.input.json';
        $input = json_encode([
            'source' => [
                'church_service_id' => $log->church_service_id,
                'transcript_path' => null,
                'audio_timeline_path' => null,
                'rms_log_path' => null,
                'transcript_hash' => null,
                'audio_timeline_hash' => null,
                'rms_log_hash' => null,
            ],
            'oos_items' => [],
            'validation_context' => ['recording_omits_songs' => false],
        ], JSON_THROW_ON_ERROR);
        Storage::disk('local')->put($inputPath, $input);
        $hash = hash('sha256', $input);
        $slots = [];

        for ($number = 0; $number < 4; $number++) {
            $model = $number < 2 ? 'gpt-5.6-luna' : 'gpt-6-luna';
            $path = "service-transcripts/ensemble-gate.slot-{$number}.json";
            $rawSlot = json_encode([
                'status' => 'valid',
                'input_hash' => $hash,
                'model' => $model,
                'artifact_disk' => 'local',
            ], JSON_THROW_ON_ERROR);
            Storage::disk('local')->put($path, $rawSlot);
            $slots[] = ['slot' => $number, 'status' => 'valid', 'path' => $path, 'model' => $model, 'sha256' => hash('sha256', $rawSlot)];
        }

        $log->forceFill(['processing_metadata' => [
            'service_structure_ensemble' => [[
                'input_path' => $inputPath,
                'input_hash' => $hash,
                'artifact_disk' => 'local',
                'slots' => $slots,
                'outcomes' => $slots,
                'composition' => ['validation_passed' => true, 'degraded' => false, 'disputes' => []],
            ]],
        ]])->save();

        $gate = app(EnsembleReviewGate::class);
        $this->assertFalse($gate->requiresReview($log->fresh()));

        $original = $log->processing_metadata->toArray();
        $questioned = $original;
        $questioned['service_structure_ensemble'][0]['composition']['disputes'] = [[
            'type' => 'song', 'start_time' => 200.0, 'end_time' => 300.0,
        ]];
        $log->forceFill(['processing_metadata' => $questioned])->save();
        $this->assertTrue($gate->requiresReview($log->fresh()));
        $this->assertFalse($gate->requiresReview($log->fresh(), [['start_time' => 500.0, 'end_time' => 1200.0]]));
        $this->assertTrue($gate->requiresReview($log->fresh(), [['start_time' => 250.0, 'end_time' => 1200.0]]));
        $questioned['service_structure_ensemble'][0]['composition']['disputes'][0]['check'] = 'shared_cue';
        $log->forceFill(['processing_metadata' => $questioned])->save();
        $this->assertFalse($gate->requiresReview($log->fresh(), [['start_time' => 250.0, 'end_time' => 1200.0]]));
        $log->forceFill(['processing_metadata' => $original])->save();

        $metadata = $log->processing_metadata->toArray();
        $metadata['service_structure_ensemble'][0]['outcomes'][0]['status'] = 'invalid';
        $metadata['service_structure_ensemble'][0]['composition']['degraded'] = true;
        $invalidSlot = json_encode([
            'status' => 'invalid',
            'input_hash' => $hash,
            'model' => $slots[0]['model'],
            'artifact_disk' => 'local',
        ], JSON_THROW_ON_ERROR);
        Storage::disk('local')->put($slots[0]['path'], $invalidSlot);
        $metadata['service_structure_ensemble'][0]['outcomes'][0]['sha256'] = hash('sha256', $invalidSlot);
        $metadata['service_structure_ensemble'][0]['slots'][0]['sha256'] = hash('sha256', $invalidSlot);
        $log->forceFill(['processing_metadata' => $metadata])->save();
        $this->assertTrue($gate->requiresReview($log->fresh()));

        $metadata['service_structure_ensemble'][0]['composition']['degraded_reviewed'] = true;
        $log->forceFill(['processing_metadata' => $metadata])->save();
        $this->assertFalse($gate->requiresReview($log->fresh()));

        // 1299 (2026-10-15): a draw recorded invalid that the running rules validate. Answering
        // recomposed all four draws, so the composition is not degraded and nothing is to review.
        $metadata['service_structure_ensemble'][0]['composition']['degraded'] = false;
        $metadata['service_structure_ensemble'][0]['composition']['degraded_reviewed'] = false;
        $log->forceFill(['processing_metadata' => $metadata])->save();
        $this->assertFalse($gate->requiresReview($log->fresh()));

        $log->forceFill(['processing_metadata' => [
            ...$log->processing_metadata->toArray(),
            'historic_import' => ['concatenation' => 'fragments'],
        ]])->save();
        $this->assertTrue($gate->requiresReview($log->fresh()));

        $log->forceFill(['processing_metadata' => [
            'service_structure_ensemble' => $log->processing_metadata->toArray()['service_structure_ensemble'],
        ]])->save();
        Storage::disk('local')->delete($slots[0]['path']);
        $this->assertTrue($gate->requiresReview($log->fresh()));
    }
}
