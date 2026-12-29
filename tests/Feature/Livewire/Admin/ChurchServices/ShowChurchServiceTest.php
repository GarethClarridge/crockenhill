<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Admin\ChurchServices;

use App\Actions\ConfirmLivestreamSermonSegment;
use App\Actions\HoldSectionForContentReview;
use App\Actions\SaveChurchServiceFromAdmin;
use App\Data\ServiceSectionMetadata;
use App\Enums\AudioProfile;
use App\Enums\ChurchServiceItemSource;
use App\Enums\MediaType;
use App\Enums\ProcessingStatus;
use App\Enums\SermonService;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionStatus;
use App\Enums\ServiceSectionType;
use App\Events\ChurchServiceCanonicalListChanged;
use App\Jobs\PublishApprovedServiceSection;
use App\Jobs\ReconcileServiceSections;
use App\Livewire\Admin\ChurchServices\AddToService;
use App\Livewire\Admin\ChurchServices\ShowChurchService;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\LivestreamSegment;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\Sermon;
use App\Models\SermonProcessingStep;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Models\User;
use App\Presenters\ChurchServiceShowPresenter;
use App\Queries\ServiceRecordingsQuery;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\OutputEdgeAnswers;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\SectionPublication\ShortTalkBoundaryEvidenceService;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Support\ChurchServiceProcessingTimeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\PublicationCandidateFixture;
use Tests\TestCase;
use Tests\Traits\BuildsTestScenarios;

class ShowChurchServiceTest extends TestCase
{
    use BuildsTestScenarios;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        config([
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.storage.transcript_disk' => 'local',
            'thumbnail-generation.storage.disk' => 'public',
        ]);

        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    #[Test]
    public function none_of_the_talk_types_remains_selected_as_a_review_answer(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk,
            'metadata' => ['talk_type' => ['reviewed' => ['value' => 'none']]],
            'needs_manual_review' => true,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSet('sectionEdits.'.$section->id.'.talk_type', 'none');
        $this->assertFalse($section->hasResolvedTalkType());
    }

    /** A talk answered "not a talk" is withheld (T11) and is no longer a review candidate on its own. */
    #[Test]
    public function a_withheld_talk_with_no_other_reason_is_not_seeded_for_review(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk,
            'metadata' => ['talk_type' => ['reviewed' => ['value' => 'none']]],
            'needs_manual_review' => false,
        ]);

        $component = Livewire::actingAs($this->admin)->test(ShowChurchService::class, ['churchService' => $service]);
        $this->assertArrayNotHasKey($section->id, $component->get('sectionEdits'));

        $section->update([
            'needs_manual_review' => true,
            'metadata' => ['talk_type' => ['reviewed' => ['value' => 'none']], 'review_flags' => ['structure_talk_fragment']],
        ]);
        Livewire::actingAs($this->admin)->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('This clip is withheld from publication.')
            ->assertSee('Is this a whole item')
            ->assertSee('No, change the details or timing')
            ->assertDontSee('Yes, it’s a whole talk');
    }

    #[Test]
    public function an_earlier_upload_stays_in_the_checks_until_its_question_is_answered(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Welcome,
            'title' => 'First welcome',
            'needs_manual_review' => true,
        ]);
        MediaProcessingLog::factory()->livestream()->completed()->create([
            'church_service_id' => $service->id,
            'extracted_date' => $service->date,
            'extracted_service' => $service->service->value,
            'created_at' => $run->created_at?->addMinute(),
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSeeInOrder(['One thing to check', 'Earlier recording', 'First welcome', 'Order of service'])
            ->assertDontSee('All checks complete')
            ->call('confirmSection', $section->id)
            ->assertSee('All checks complete');
    }

    #[Test]
    public function a_plan_check_and_a_reading_show_progress_without_claiming_the_plan_is_checked(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();
        $service->update(['needs_review' => true]);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::BibleReading,
            'needs_manual_review' => true,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSeeInOrder(['0 of 2 checks complete', 'Is this part of the service correct?', 'Does the plan reflect what happened?'])
            ->call('confirmSection', $section->id)
            ->assertSee('1 of 2 checks complete')
            ->assertDontSee('All checks complete')
            ->call('markServiceReviewed', $service->id)
            ->assertSee('All checks complete');
    }

    #[Test]
    public function it_presents_one_unified_service_record(): void
    {
        [$service] = $this->workbenchServiceWithRun();

        ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'title' => 'Welcome and notices',
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Order of service')
            ->assertDontSee('Jump to first attention row')
            ->assertDontSee('Classified livestream runs');
    }

    #[Test]
    public function it_shows_which_recording_the_sermon_and_the_songs_came_from(): void
    {
        [$service, $songs] = $this->workbenchServiceWithRun();
        $songs->update(['original_filename' => 'whole-service.mp4', 'superseded_at' => now()]);
        ChurchServiceItem::factory()->count(2)->sequence(['position' => 1], ['position' => 2])->create([
            'church_service_id' => $service->id,
            'type' => 'song',
            'section_type' => ServiceSectionType::Song,
            'livestream_processing_id' => $songs->processing_id,
        ]);
        $page = Livewire::actingAs($this->admin)->test(ShowChurchService::class, ['churchService' => $service]);
        $page->assertDontSee('Recordings used');

        $identity = ['extracted_date' => '2026-06-07', 'extracted_service' => SermonService::Morning];
        $sermon = Sermon::factory()->create(['date' => '2026-06-07', 'service' => SermonService::Morning, 'title' => 'Living Water', 'audio_file_path' => 'sermons/second.mp3']);
        MediaProcessingLog::factory()->audio()->completed()->create([...$identity, 'original_filename' => 'first.mp3', 'sermon_id' => $sermon->id]);
        MediaProcessingLog::factory()->audio()->completed()->create([...$identity, 'original_filename' => 'second.mp3', 'sermon_id' => $sermon->id, 'source_file_path' => $sermon->audio_file_path]);
        MediaProcessingLog::factory()->audio()->failed()->create([...$identity, 'original_filename' => 'failed.mp3', 'sermon_id' => $sermon->id]);

        $used = fn (): array => collect(app(ServiceRecordingsQuery::class)->forService($service->fresh()))
            ->mapWithKeys(fn (array $recording): array => [$recording['filename'] => $recording['unused'] ?? implode(' · ', $recording['used_for'])])
            ->sortKeys()->all();
        $this->assertSame([
            'failed.mp3' => 'Not used for the sermon or songs',
            'first.mp3' => 'Not used for the sermon or songs',
            'second.mp3' => 'The sermon “Living Water”',
            'whole-service.mp4' => '2 songs',
        ], $used());
        $page->call('$refresh')->assertSeeInOrder(['Recordings used', 'Living Water', 'second.mp3', 'whole-service.mp4']);

        MediaProcessingLog::query()->where('original_filename', 'failed.mp3')->update(['source_file_path' => 'sermons/replacement.mp3']);
        $sermon->update(['audio_file_path' => 'sermons/replacement.mp3']);
        $this->assertSame('The sermon “Living Water”', $used()['failed.mp3'], 'It failed after its sound had replaced the sermon’s.');
        $this->assertSame('Not used for the sermon or songs', $used()['second.mp3']);

        MediaProcessingLog::factory()->audio()->pending()->create([...$identity, 'original_filename' => 'queued.mp3']);
        $this->assertSame('Waiting to be processed', $used()['queued.mp3']);

        $sermon->update(['livestream_processing_id' => $songs->processing_id]);
        $this->assertSame('The sermon “Living Water” · 2 songs', $used()['whole-service.mp4']);
        $this->assertSame('Not used for the sermon or songs', $used()['second.mp3']);
    }

    #[Test]
    public function it_renders_one_long_date_heading_without_a_duplicate_back_action(): void
    {
        $service = ChurchService::factory()->create([
            'date' => '2026-06-14',
            'service' => SermonService::Morning,
        ]);

        $html = $this->actingAs($this->admin)
            ->get(route('admin.services.show', $service))
            ->assertOk()
            ->getContent();

        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('Sunday 14 June 2026', $html);
        $this->assertStringNotContainsString('py-24 text-center font-display text-6xl', $html);
        $this->assertStringContainsString('Morning service', $html);
        $this->assertStringNotContainsString('Back to services', $html);
    }

    #[Test]
    public function it_explains_openlp_and_email_plan_coverage(): void
    {
        $openLpService = ChurchService::factory()->create();
        ChurchServiceItem::factory()->create([
            'church_service_id' => $openLpService->id,
            'source' => 'openlp',
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $openLpService])
            ->assertSee('Presentation plan from OpenLP. It usually contains slide-backed items only');

        $emailService = ChurchService::factory()->create();
        ChurchServiceItem::factory()->create([
            'church_service_id' => $emailService->id,
            'source' => 'email',
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $emailService])
            ->assertSee('Plan imported from an email. It may describe more of the service');
    }

    #[Test]
    public function it_shows_every_source_that_contributed_to_a_planned_item(): void
    {
        $service = ChurchService::factory()->create(['source' => 'manual']);
        ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'source' => ChurchServiceItemSource::Manual,
            'section_type' => ServiceSectionType::Notices,
            'title' => 'Notices',
            'metadata' => [
                'source_evidence' => [
                    'email' => ['titles' => ['Notices (see above)']],
                    'openlp' => ['titles' => ['Notices']],
                    'livestream' => ['titles' => ['Notices']],
                ],
            ],
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Email + OpenLP + Recording plan')
            ->assertSee('Email')
            ->assertSee('OpenLP')
            ->assertSee('Recording')
            ->assertDontSee('MANUAL')
            ->assertSee('This plan combines items from more than one source.');
    }

    #[Test]
    public function its_empty_states_preserve_the_service_context(): void
    {
        $service = ChurchService::factory()->create();

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSeeHtml('churchServiceId='.$service->id)
            ->assertSeeHtml(route('admin.services.upload-recording', ['churchServiceId' => $service->id]));
    }

    #[Test]
    public function edit_query_parameter_opens_the_prefilled_order_of_service_editor(): void
    {
        $service = ChurchService::factory()->create([
            'date' => '2026-05-10',
            'service' => SermonService::Evening,
        ]);

        ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'title' => 'Opening prayer',
            'section_type' => ServiceSectionType::Prayer,
        ]);

        Livewire::withQueryParams(['edit' => '1'])
            ->actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSet('edit', true)
            ->assertSet('form.date', '2026-05-10')
            ->assertSet('form.service', SermonService::Evening->value)
            ->assertSet('form.items.0.title', 'Opening prayer')
            ->assertSee('Save plan');
    }

    #[Test]
    public function it_edits_planned_items_in_place_and_clears_the_review_flag(): void
    {
        $service = ChurchService::factory()->create([
            'date' => '2026-05-10',
            'service' => SermonService::Morning,
            'needs_review' => true,
        ]);

        ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'title' => 'Welcome',
            'section_type' => ServiceSectionType::Welcome,
        ]);

        $song = Song::factory()->create([
            'title' => 'Closing Song',
            'canonical_key' => 'closing song',
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->call('startEditingOrderOfService')
            ->call('addItem')
            ->set('form.items.1.section_type', ServiceSectionType::Song->value)
            ->set('form.items.1.title', 'Closing')
            ->assertSee('Closing Song')
            ->call('selectSong', 1, $song->id)
            ->call('moveItemUp', 1)
            ->set('form.items.1.title', 'Welcome and notices')
            ->call('save')
            ->assertNoRedirect()
            ->assertSet('edit', false)
            ->assertDispatched('notify', type: 'success', message: 'Service updated');

        $service->refresh();
        $service->load(['items' => fn ($query) => $query->orderBy('position')]);

        $this->assertFalse($service->needs_review);
        $this->assertSame('Closing Song', $service->items[0]->title);
        $this->assertSame($song->id, $service->items[0]->song_id);
        $this->assertSame('Welcome and notices', $service->items[1]->title);
    }

    #[Test]
    public function ordering_conflicts_remain_on_the_service_page_as_form_errors(): void
    {
        $service = ChurchService::factory()->create();
        ChurchServiceItem::factory()->create(['church_service_id' => $service->id]);

        $this->mock(SaveChurchServiceFromAdmin::class, function ($mock): void {
            $mock->shouldReceive('execute')
                ->once()
                ->andThrow(new \RuntimeException('Service item ordering conflict: reload and try again.'));
        });

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->call('startEditingOrderOfService')
            ->call('save')
            ->assertHasErrors(['form.items'])
            ->assertSet('edit', true)
            ->assertNoRedirect();
    }

    // -------------------------------------------------------------------------
    // Failure parity
    // -------------------------------------------------------------------------

    #[Test]
    public function it_builds_the_service_show_read_model_outside_the_livewire_component(): void
    {
        $processingId = '55555555-5555-5555-5555-555555555555';

        $churchService = ChurchService::factory()->create([
            'date' => '2026-05-03',
            'service' => SermonService::Morning->value,
            'import_metadata' => [
                'confidence_score' => 0.52,
                'warnings' => ['Check the incoming order before publishing.'],
                'livestream_projection' => [
                    'processing_id' => $processingId,
                ],
            ],
        ]);

        ChurchServiceItem::factory()->livestream()->create([
            'church_service_id' => $churchService->id,
            'position' => 1,
            'title' => 'Sermon',
            'livestream_processing_id' => $processingId,
        ]);

        $run = MediaProcessingLog::factory()->livestream()->completed()->create([
            'processing_id' => $processingId,
            'church_service_id' => null,
            'extracted_date' => null,
            'extracted_service' => null,
        ]);

        $readModel = app(ChurchServiceShowPresenter::class)->present($churchService);

        $this->assertSame(['Check the incoming order before publishing.'], $readModel->warnings);
        $this->assertSame(0.52, $readModel->confidenceScore);
        $this->assertCount(1, $readModel->processingRunViews);
        $this->assertTrue($readModel->processingRunViews[0]->run->is($run));
    }

    #[Test]
    public function status_summary_reports_when_a_section_needs_review(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'title' => 'Flagged Song',
            'needs_manual_review' => true,
        ]);

        $html = Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->html();

        $this->assertStringContainsString('Needs review', $html);
        $this->assertStringContainsString('Is this part of the service correct?', $html);
        $this->assertStringNotContainsString('pipeline-step-3-Review', $html);
    }

    #[Test]
    public function church_service_workflow_pages_use_the_shared_admin_composition_components(): void
    {
        config(['media-processing.section_publishing.enabled' => true]);

        Livewire::actingAs($this->admin)
            ->test(AddToService::class)
            ->assertSee('Add to service')
            ->assertSeeHtml('wire:target="importPlan"');
    }

    #[Test]
    public function it_can_delete_a_broken_upload_from_the_service_page_and_redirect_when_the_service_is_removed(): void
    {
        $processingId = '33333333-3333-3333-3333-333333333333';

        $churchService = ChurchService::factory()->create([
            'date' => '2026-04-20',
            'service' => SermonService::Morning->value,
            'source' => 'livestream',
            'needs_review' => true,
            'import_metadata' => [
                'livestream_projection' => [
                    'projected_at' => now()->toIso8601String(),
                ],
            ],
        ]);

        $log = MediaProcessingLog::factory()->livestream()->completed()->create([
            'processing_id' => $processingId,
            'status' => ProcessingStatus::Completed,
            'church_service_id' => null,
            'extracted_date' => '2026-04-20',
            'extracted_service' => SermonService::Morning->value,
        ]);

        $sermon = Sermon::factory()->fromLivestream()->create([
            'livestream_processing_id' => $processingId,
            'audio_file_path' => 'sermons/audio/'.$processingId.'_sermon.mp3',
        ]);

        $log->update([
            'sermon_id' => $sermon->id,
            'audio_file_path' => $sermon->audio_file_path,
        ]);

        ChurchServiceItem::factory()->livestream()->create([
            'church_service_id' => $churchService->id,
            'position' => 1,
            'title' => 'Sermon',
            'livestream_processing_id' => $processingId,
            'metadata' => [
                'livestream_projection' => [
                    'confidence_level' => 'high',
                ],
            ],
        ]);

        Storage::disk('public')->put('sermons/audio/'.$processingId.'_sermon.mp3', 'audio');

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $churchService])
            ->call('deleteUpload', $log->id)
            ->assertRedirect(route('admin.services.index'));

        $this->assertDatabaseMissing('media_processing_logs', ['id' => $log->id]);
        $this->assertDatabaseMissing('sermons', ['id' => $sermon->id]);
        $this->assertDatabaseMissing('church_services', ['id' => $churchService->id]);
    }

    #[Test]
    public function it_shows_repaired_runs_found_via_item_projection_columns(): void
    {
        $processingId = '44444444-4444-4444-4444-444444444444';

        $churchService = ChurchService::factory()->create([
            'date' => '2026-04-27',
            'service' => SermonService::Morning->value,
            'source' => 'livestream',
            'import_metadata' => [
                'livestream_projection' => [
                    'projected_at' => now()->toIso8601String(),
                ],
            ],
        ]);

        ChurchServiceItem::factory()->livestream()->create([
            'church_service_id' => $churchService->id,
            'position' => 1,
            'title' => 'Sermon',
            'livestream_processing_id' => $processingId,
            'metadata' => [
                'livestream_projection' => [
                    'confidence_level' => 'high',
                ],
            ],
        ]);

        $log = MediaProcessingLog::factory()->livestream()->completed()->create([
            'processing_id' => $processingId,
            'church_service_id' => null,
            'extracted_date' => null,
            'extracted_service' => null,
            'processing_metadata' => [
                'repair' => [
                    'original_extracted_date' => '2026-04-27',
                    'original_extracted_service' => SermonService::Morning->value,
                ],
            ],
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $churchService])
            ->assertSee($log->processing_id)
            ->assertDontSee('Reclassify')
            ->assertSee('Delete upload');
    }

    #[Test]
    public function failed_runs_without_sections_render_a_summary_alongside_the_plan(): void
    {
        $service = ChurchService::factory()->create([
            'date' => '2026-05-22',
            'service' => SermonService::Morning->value,
        ]);

        ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'title' => 'Ghost planned item',
        ]);

        $run = MediaProcessingLog::factory()->livestream()->failed()->create([
            'extracted_date' => $service->date,
            'extracted_service' => $service->service->value,
            'created_at' => now()->subMonths(2),
            'updated_at' => now()->subMonths(2),
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Processing failed')
            ->assertSee('No sections were produced from this upload.')
            ->assertSee('Delete upload')
            ->assertSee('Ghost planned item')
            ->assertSee('Plan only');

        $this->assertSame('failed', $run->fresh()?->status->value);
    }

    #[Test]
    public function completed_runs_without_sections_render_the_empty_run_alongside_the_plan(): void
    {
        $service = ChurchService::factory()->create([
            'date' => '2026-05-22',
            'service' => SermonService::Morning->value,
        ]);

        ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'title' => 'Unproduced planned item',
        ]);

        MediaProcessingLog::factory()->livestream()->completed()->create([
            'extracted_date' => $service->date,
            'extracted_service' => $service->service->value,
            'sermon_id' => null,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('We couldn’t identify any parts of this recording.')
            ->assertSee('Unproduced planned item')
            ->assertSee('Plan only');
    }

    #[Test]
    public function planned_only_rows_show_one_not_detected_explanation_when_a_run_has_sections(): void
    {
        $service = ChurchService::factory()->create([
            'date' => '2026-05-22',
            'service' => SermonService::Morning->value,
        ]);

        ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'title' => 'Unmatched planned item',
        ]);

        $run = MediaProcessingLog::factory()->livestream()->completed()->create([
            'extracted_date' => $service->date,
            'extracted_service' => $service->service->value,
            'sermon_id' => null,
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Welcome->value,
            'section_order' => 1,
            'title' => 'Detected welcome',
        ]);

        $html = Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->html();

        $this->assertStringContainsString('Compare other entries', $html);
        $this->assertStringContainsString('1 unmatched', $html);
        $this->assertMatchesRegularExpression('/Detected welcome.*?<details[^>]*>\s*<summary[^>]*>Compare other entries.*?Unmatched planned item.*?<\/details>/s', $html);
        $this->assertStringNotContainsString('Not detected', $html);
    }

    // -------------------------------------------------------------------------
    // Inline section review (P3.2)
    // -------------------------------------------------------------------------

    #[Test]
    public function the_workbench_renders_auto_trim_video_runs_and_their_sections(): void
    {
        [$service] = $this->workbenchServiceWithRun();

        // Auto-trim video runs produce service sections through the same
        // segmentation pipeline as livestreams, so the workbench renders
        // their run cards and review panels …
        $autoTrimRun = MediaProcessingLog::factory()->video()->completed()->create([
            'extracted_date' => '2026-06-07',
            'extracted_service' => SermonService::Morning->value,
            'sermon_id' => null,
            'processing_metadata' => [
                'video_processing_mode' => MediaProcessingLog::VIDEO_PROCESSING_MODE_AUTO_TRIM,
            ],
        ]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $autoTrimRun->id,
            'church_service_item_id' => null,
            'title' => 'Auto Trim Flagged Section',
            'needs_manual_review' => true,
        ]);

        // … while plain (full_video) runs stay off the service page.
        $plainVideoRun = MediaProcessingLog::factory()->video()->completed()->create([
            'extracted_date' => '2026-06-07',
            'extracted_service' => SermonService::Morning->value,
            'sermon_id' => null,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSeeHtml('id="processing-run-'.$autoTrimRun->id.'"')
            ->assertSee('Auto Trim Flagged Section')
            ->assertSeeHtml('section-review-panel-'.$section->id)
            ->assertDontSeeHtml('id="processing-run-'.$plainVideoRun->id.'"');
    }

    /**
     * @return array{0: ChurchService, 1: MediaProcessingLog}
     */
    private function workbenchServiceWithRun(): array
    {
        $service = ChurchService::factory()->create([
            'date' => '2026-06-07',
            'service' => SermonService::Morning,
            'needs_review' => false,
        ]);

        $run = MediaProcessingLog::factory()->livestream()->completed()->create([
            'extracted_date' => '2026-06-07',
            'extracted_service' => SermonService::Morning->value,
            'sermon_id' => null,
        ]);

        return [$service, $run];
    }

    /**
     * The proposal is shown, not preselected: saving the speaker (which every short
     * talk needs) must not confirm the detector's guess as a side effect.
     */
    #[Test]
    public function a_short_talk_panel_shows_the_proposal_but_leaves_the_talk_type_unchosen(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'title' => 'Mission update',
            'needs_manual_review' => true,
            'metadata' => ['talk_type' => ['proposed' => 'partner_update']],
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Talk type review')
            ->assertSee('Church Update')
            ->assertSee('None of these types (do not publish)')
            ->assertSee('Suggested type ·')
            ->assertSee('Choose the type you remember.')
            ->assertSet('sectionEdits.'.$section->id.'.talk_type', '');
    }

    #[Test]
    public function a_short_talk_panel_prefills_the_confirmed_talk_type(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'title' => 'Mission update',
            'needs_manual_review' => true,
            'metadata' => ['talk_type' => [
                'proposed' => 'childrens_talk',
                'reviewed' => ['value' => 'partner_update', 'user_id' => $this->admin->id, 'at' => now()->toIso8601String()],
            ]],
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertDontSee('What kind of talk was this?')
            ->assertSet('sectionEdits.'.$section->id.'.talk_type', 'partner_update');
    }

    #[Test]
    public function it_renders_inline_review_panels_for_flagged_sections(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'title' => 'Flagged Song',
            'needs_manual_review' => true,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Manual review')
            ->assertSee('What happened?')
            ->assertSee('Title')
            ->assertSeeHtml('id="section-'.$section->id.'"')
            ->assertSeeHtml('wire:click="saveSection('.$section->id.')"')
            ->assertSet('sectionEdits.'.$section->id.'.title', 'Flagged Song');
    }

    #[Test]
    public function it_surfaces_short_talk_boundary_evidence_and_a_bounded_end_control(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'title' => "Children's Talk",
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'metadata' => [
                'talk_speaker' => [
                    'reviewed' => [
                        'preacher_id' => null,
                        'preacher_name' => 'Mary Helper',
                        'source' => 'manual',
                    ],
                ],
                'short_talk_boundary' => [
                    'candidate' => [
                        'kind' => 'inclusive',
                        'start_time' => 600.0,
                        'end_time' => 900.0,
                    ],
                    'tail' => [
                        'status' => 'available',
                        'text' => 'Let us pray together now.',
                    ],
                    'following_sections' => [],
                ],
            ],
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Words near the proposed ending')
            ->assertSee('before publication')
            ->assertSee('Let us pray together now.')
            ->assertSee('Where should the talk finish?')
            ->assertSee('Use minutes:seconds')
            ->assertSet('sectionEdits.'.$section->id.'.end_time', sprintf('%d:%06.3f', intdiv((int) $section->end_time, 60), fmod((float) $section->end_time, 60)));
    }

    /**
     * §4053 (run 1319): the clip stopped at 875.54 and the page quoted the prayer's invitation, which
     * starts there, as how the recording ends (#1564 part 4).
     */
    #[Test]
    public function a_talk_with_a_clip_shows_the_words_of_its_own_cut(): void
    {
        [$service, $talk] = $this->talkWithTranscript(cutEnd: 875.54);

        $ending = $this->talkEndingShownFor($service, $talk);

        $this->assertStringContainsString('How this clip ends', $ending);
        $this->assertStringContainsString('what we’ll be endeavouring to do', $ending);
        $this->assertStringNotContainsString('let’s turn to God’s word', $ending);
        $this->assertStringNotContainsString('cuts across', $ending);
    }

    #[Test]
    public function a_clip_cut_later_than_the_section_shows_the_words_after_the_section(): void
    {
        [$service, $talk] = $this->talkWithTranscript(cutEnd: 884.0);

        $this->assertStringContainsString('Let us pray.', $this->talkEndingShownFor($service, $talk));
    }

    #[Test]
    public function a_line_the_clip_cuts_across_is_marked_rather_than_shown_as_heard(): void
    {
        [$service, $talk] = $this->talkWithTranscript(cutEnd: 877.0);

        $this->assertMatchesRegularExpression(
            '/let’s turn to God’s word, shall we.*The clip cuts across this line, so you may hear only part of it\./s',
            $this->talkEndingShownFor($service, $talk),
        );
    }

    /**
     * Shortening a talk clears its files and leaves the old cut's record behind; a clip cut before
     * cuts were recorded has files and no record; another run's record is not this clip's.
     *
     * @param  array<string, mixed>  $changes
     */
    #[Test]
    #[DataProvider('talksWithNoMatchedClip')]
    public function words_that_cannot_be_matched_to_a_clip_are_labelled_as_proposed(array $changes, ?string $cutBy = null): void
    {
        [$service, $talk] = $this->talkWithTranscript(cutEnd: 875.54, changes: $changes, cutBy: $cutBy);

        $ending = $this->talkEndingShownFor($service, $talk);

        $this->assertStringNotContainsString('How this clip ends', $ending);
        $this->assertStringContainsString('Words near the proposed ending', $ending);
        $this->assertStringContainsString('We can’t match these words to a clip', $ending);
        $this->assertStringContainsString('let’s turn to God’s word', $ending);
        $this->assertStringContainsString('Where should the talk finish?', $ending);
    }

    /** @return array<string, array{0: array<string, mixed>, 1?: string}> */
    public static function talksWithNoMatchedClip(): array
    {
        return [
            'no files' => [['extracted_audio_path' => null]],
            'no record of the cut' => [['metadata' => []]],
            'a record from another run' => [[], 'another-run'],
        ];
    }

    /**
     * A pending talk detected as ending at 878.88.
     *
     * @param  array<string, mixed>  $changes
     * @return array{0: ChurchService, 1: ServiceSection}
     */
    private function talkWithTranscript(float $cutEnd, array $changes = [], ?string $cutBy = null): array
    {
        Storage::fake('local');
        config(['media-processing.storage.temp_disk' => 'local', 'media-processing.storage.transcript_disk' => 'local']);
        [$service, $run] = $this->workbenchServiceWithRun();
        $path = 'service-transcripts/talk-'.$run->processing_id.'.normalized.json';
        Storage::disk('local')->put($path, json_encode(['duration' => 1100.0, 'source' => 'mock', 'cues' => [
            ['start' => 860.0, 'end' => 875.5, 'text' => 'So that’s what we’ll be endeavouring to do a bit later.'],
            ['start' => 875.54, 'end' => 878.88, 'text' => 'Well, let’s turn to God’s word, shall we, in prayer once'],
            ['start' => 880.0, 'end' => 883.0, 'text' => 'Let us pray.'],
        ]], JSON_THROW_ON_ERROR));
        $run->putServiceTranscriptPath($path);

        $talk = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'title' => 'The church overseas',
            'start_time' => 600.0,
            'end_time' => 878.88,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'extracted_audio_path' => 'section-publications/talk.mp3',
            'metadata' => ['publication_candidate_extraction' => [
                'processing_id' => $cutBy ?? $run->processing_id,
                'segments' => [['start_time' => 600.0, 'end_time' => $cutEnd]],
            ]],
            ...$changes,
        ]);
        $talk->metadata = ServiceSectionMetadata::fromArray([
            ...($talk->metadata?->toArray() ?? []),
            ShortTalkBoundaryEvidenceService::METADATA_KEY => app(ShortTalkBoundaryEvidenceService::class)->assess($talk),
        ]);
        $talk->save();

        return [$service, $talk];
    }

    private function talkEndingShownFor(ChurchService $service, ServiceSection $talk): string
    {
        $html = Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSeeHtml('section-review-panel-'.$talk->id)
            ->html();

        $this->assertSame(1, preg_match('/data-talk-ending="'.$talk->id.'".*?Where should the talk finish\?/s', $html, $shown), 'The talk’s ending is not shown.');

        return html_entity_decode($shown[0], ENT_QUOTES);
    }

    #[Test]
    public function it_confirms_one_section_without_saving_the_edit_form(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Welcome->value,
            'title' => 'Confirmed welcome',
            'needs_manual_review' => true,
            'metadata' => [
                'review_reason' => 'structure_low_confidence',
                'review_flags' => ['structure_low_confidence'],
            ],
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSeeInOrder(['Was this a welcome?', 'Confirmed welcome', 'Leave for later', 'Order of service'])
            ->assertSee('Yes, it was a welcome')
            ->call('confirmSection', $section->id)
            ->assertDispatched('notify', type: 'success', message: 'Answer saved.')
            ->assertSee('All checks complete')
            ->assertDontSee('Confirm these items are correct');

        $fresh = $section->fresh();
        $metadata = $fresh?->metadata?->toArray() ?? [];

        $this->assertFalse($fresh?->needs_manual_review);
        $this->assertArrayNotHasKey('review_flags', $metadata);
        $this->assertSame('Confirmed welcome', $fresh?->title);
    }

    #[Test]
    public function a_talk_doubted_in_two_ways_is_asked_one_question_at_a_time_and_each_answer_settles_only_its_own(): void
    {
        Queue::fake();
        [$service, $run] = $this->workbenchServiceWithRun();
        $talk = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'title' => 'The holy catholic church',
            'needs_manual_review' => true,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'metadata' => [
                'review_reason' => 'talk_speaker_no_match',
                'review_flags' => ['structure_ensemble_disagrees', 'talk_speaker_review'],
                'talk_type' => ['reviewed' => ['value' => 'childrens_talk']],
            ],
        ]);

        $page = Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Does this talk start in the right place?')
            ->assertSee('2 more questions about this after this one.')
            ->assertSee('Yes, it starts in the right place')
            ->assertDontSee('Is this part of the service correct?')
            ->assertDontSee('Who spoke?')
            ->assertDontSee('Talk type');

        $page->call('confirmSection', $talk->id)
            ->assertSee('Does this talk end in the right place?')
            ->assertSee('Yes, it ends in the right place')
            ->assertDontSee('Does this talk start in the right place?')
            ->assertDontSee('Who spoke?');

        $page->call('confirmSection', $talk->id)
            ->assertSee('Who gave this talk?')
            ->assertSee('Who spoke?')
            ->assertSee('Save the speaker')
            ->assertDontSee('Yes, it ends in the right place');
        $talk->refresh();
        $this->assertTrue($talk->needs_manual_review);
        $this->assertSame(['talk_speaker_review'], $talk->metadata?->toArray()['review_flags']);

        $page->set("speakerEdits.{$talk->id}.speaker_name", 'Visiting Speaker')
            ->call('saveSection', $talk->id);
        $talk->refresh();
        $this->assertSame('Visiting Speaker', $talk->publicationTalkSpeaker()['preacher_name'] ?? null);
        $this->assertFalse($talk->needs_manual_review);
        $this->assertEqualsCanonicalizing(['start_point', 'end_point', 'speaker'], array_keys($talk->metadata?->toArray()['manual_review']['answers']));
    }

    /**
     * V4 (17 December 2026): the speaker question offered no candidates. It now offers the
     * speakers the service's own text named and any voice at the naming bar, never a weak
     * voice-only guess, names a written name no record matches, and a candidate fills the answer.
     */
    #[Test]
    public function the_speaker_question_offers_the_candidates_the_evidence_supports(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();
        $named = Preacher::factory()->create(['name' => 'John Carrick']);
        $alsoNamed = Preacher::factory()->create(['name' => 'John Sage']);
        $strongVoice = Preacher::factory()->create(['name' => 'Mark Drury']);
        $weakVoice = Preacher::factory()->create(['name' => 'Weak Voice Guess']);
        $talk = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'needs_manual_review' => true,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'metadata' => [
                'review_reason' => 'talk_speaker_no_match',
                'review_flags' => ['talk_speaker_review'],
                'talk_type' => ['reviewed' => ['value' => 'partner_update']],
                'talk_speaker' => ['predicted' => [
                    'preacher_id' => null,
                    'preacher_name' => null,
                    'candidates' => [
                        ['preacher_id' => $strongVoice->id, 'preacher_name' => 'Mark Drury', 'score' => 0.91],
                        ['preacher_id' => $named->id, 'preacher_name' => 'John Carrick', 'score' => 0.62],
                        ['preacher_id' => $alsoNamed->id, 'preacher_name' => 'John Sage', 'score' => null],
                        ['preacher_id' => $weakVoice->id, 'preacher_name' => 'Weak Voice Guess', 'score' => 0.24],
                    ],
                    'naming' => [
                        'proposals' => [$named->id, $alsoNamed->id],
                        'unresolved_names' => ['Owen', 'Ezekiel', 'John 3:16'],
                    ],
                ]],
            ],
        ]);

        $page = Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Who gave this talk?')
            ->assertSeeInOrder(['Suggested speakers', 'Mark Drury', 'voice matches', 'John Carrick', 'named in the service', 'John Sage', 'named in the service'])
            ->assertSeeHtml("chooseSpeaker({$talk->id}, {$named->id})")
            ->assertDontSeeHtml("chooseSpeaker({$talk->id}, {$weakVoice->id})")
            ->assertSee('The service names “Owen”, who isn’t on the speaker list. Type their full name if you know it.', false)
            ->assertDontSee('The service names “Ezekiel”', false)
            ->assertDontSee('The service names “John 3:16”', false)
            ->assertDontSee('Leave it blank if this was not a talk');

        $page->call('chooseSpeaker', $talk->id, $named->id)
            ->assertSet("speakerEdits.{$talk->id}.speaker_name", 'John Carrick')
            ->assertSet("speakerEdits.{$talk->id}.preacher_id", (string) $named->id)
            ->call('chooseSpeaker', $talk->id, $weakVoice->id)
            ->assertSet("speakerEdits.{$talk->id}.speaker_name", 'John Carrick');
    }

    /**
     * A partner video or promo has no one speaker, and a published talk must carry a preacher, so
     * the organisation is named instead (operator, 17 December 2026): the church in one click,
     * or the partner typed in.
     */
    #[Test]
    public function a_talk_with_no_single_speaker_is_answered_with_the_organisation(): void
    {
        Queue::fake();
        [$service, $run] = $this->workbenchServiceWithRun();
        $talk = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'title' => 'Holiday club promo',
            'needs_manual_review' => true,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'metadata' => [
                'review_reason' => 'talk_speaker_no_match',
                'review_flags' => ['talk_speaker_review'],
                'talk_type' => ['reviewed' => ['value' => 'church_update']],
            ],
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('No single speaker, such as a partner video or a promo? Name the organisation: type the mission partner, or choose the church.')
            ->call('chooseChurchAsSpeaker', $talk->id)
            ->assertSet("speakerEdits.{$talk->id}.speaker_name", 'Crockenhill Baptist Church')
            ->assertSet("speakerEdits.{$talk->id}.preacher_id", '')
            ->call('saveSection', $talk->id)
            ->assertHasNoErrors();

        $talk->refresh();
        $this->assertSame('Crockenhill Baptist Church', $talk->publicationTalkSpeaker()['preacher_name'] ?? null);
        $this->assertFalse($talk->needs_manual_review);
    }

    #[Test]
    public function publishing_waits_for_the_questions_before_it(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();
        $talk = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'needs_manual_review' => false,
            'extracted_video_path' => 'sermons/sections/talk.mp4',
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertDontSee('Publish this clip')
            ->assertDontSee('Don’t publish this clip')
            ->call('approve', $talk->id)
            ->assertDispatched('notify', type: 'error', message: 'Answer “What kind of talk was this?” first.');

        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $talk->fresh()?->publication_status);
    }

    #[Test]
    public function it_hides_confirm_for_sections_that_are_not_one_click_confirmable(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        $unmatchedSong = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'title' => 'Unmatched song',
            'church_service_item_id' => null,
            'needs_manual_review' => false,
            'confidence' => 0.99,
            'song_match_type' => 'unmatched',
        ]);

        $html = Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertDontSee('Confirm these items are correct')
            ->html();

        // The panel still renders (the song is flagged), but Confirm is withheld
        // because resolving the match — not a one-click confirm — is the action.
        $this->assertStringContainsString('Unmatched song', $html);
        $this->assertStringNotContainsString('wire:click="confirmSection('.$unmatchedSong->id.')"', $html);
    }

    #[Test]
    public function it_does_not_seed_edit_state_for_clean_sections(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        $clean = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'needs_manual_review' => false,
            'confidence' => 1.0,
        ]);

        $component = Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service]);

        $this->assertArrayNotHasKey($clean->id, $component->get('sectionEdits'));
    }

    #[Test]
    public function it_saves_section_edits_inline_on_the_workbench(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'title' => 'Original Title',
            'needs_manual_review' => true,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->set("sectionEdits.{$section->id}.section_type", ServiceSectionType::Prayer->value)
            ->set("sectionEdits.{$section->id}.title", 'Updated Title')
            ->call('saveSection', $section->id)
            ->assertDispatched('notify', type: 'success', message: 'Section changes saved.');

        $section->refresh();
        $this->assertSame(ServiceSectionType::Prayer, $section->section_type);
        $this->assertSame('Updated Title', $section->title);
    }

    #[Test]
    public function it_merges_adjacent_sections_inline_on_the_workbench(): void
    {
        Queue::fake();

        [$service, $run] = $this->workbenchServiceWithRun();

        $first = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'section_order' => 1,
            'needs_manual_review' => true,
            'start_time' => 100.0,
            'end_time' => 107.0,
        ]);

        $second = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'section_order' => 2,
            'needs_manual_review' => true,
            'start_time' => 107.0,
            'end_time' => 231.0,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Merge with the next Song section')
            ->call('initiateMerge', $first->id, $second->id)
            ->assertSee('Merge these two Song sections into one?')
            ->call('confirmMerge')
            ->assertDispatched('notify', type: 'success', message: 'Sections merged successfully.');

        // The action keeps the longer section and absorbs the shorter one.
        $second->refresh();
        $this->assertSame(100.0, $second->start_time);
        $this->assertSame(231.0, $second->end_time);
        $this->assertDatabaseMissing('service_sections', ['id' => $first->id]);
    }

    #[Test]
    public function a_fragment_after_a_reading_and_greeting_must_be_checked_before_publication(): void
    {
        Queue::fake();
        [$service, $run] = $this->workbenchServiceWithRun();
        Storage::disk('public')->put('sermons/audio/first.mp3', 'audio');
        $talk = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id, 'section_order' => 7, 'section_type' => ServiceSectionType::ShortTalk,
            'start_time' => 557, 'end_time' => 797, 'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval,
            'extracted_audio_path' => 'sermons/audio/first.mp3',
            'metadata' => [
                'talk_speaker' => ['reviewed' => ['preacher_name' => 'Visiting Speaker', 'source' => 'manual']],
                'talk_type' => ['reviewed' => ['value' => 'childrens_talk']],
            ],
        ]);
        foreach ([8 => ServiceSectionType::BibleReading, 9 => ServiceSectionType::Other, 10 => ServiceSectionType::ShortTalk] as $order => $type) {
            ServiceSection::factory()->create([
                'media_processing_log_id' => $run->id, 'section_order' => $order, 'section_type' => $type,
                'start_time' => $order * 100, 'end_time' => $order * 100 + ($order === 9 ? 5 : 38),
                'needs_manual_review' => $order === 10,
                'metadata' => ['review_flags' => $order === 10 ? ['structure_talk_fragment'] : []],
            ]);
        }
        Livewire::actingAs($this->admin)->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Is this a whole talk')
            ->assertDontSee('Publish this clip')
            ->assertSee('Merge the next talk and what separates it into this talk')
            ->call('initiateInterruptedTalkMerge', $talk->id)
            ->call('confirmInterruptedTalkMerge');
        $this->assertSame(1038.0, $talk->refresh()->end_time);
        $this->assertNull($talk->extracted_audio_path);
        $this->assertSame(ServiceSectionPublicationStatus::NotApplicable, $talk->publication_status);
    }

    #[Test]
    public function an_interrupted_group_gets_one_answer_bound_to_every_talk_in_the_group(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();
        $talks = [];
        foreach ([1, 2, 3, 4, 5] as $order) {
            $talk = $order % 2 === 1;
            $section = ServiceSection::factory()->create([
                'media_processing_log_id' => $run->id, 'section_order' => $order,
                'section_type' => $talk ? ServiceSectionType::ShortTalk : ServiceSectionType::Prayer,
                'title' => "Part {$order}", 'start_time' => $order * 100, 'end_time' => $order * 100 + 90,
                'needs_manual_review' => $talk, 'confidence' => 1,
                'metadata' => ['review_flags' => $talk ? ['structure_talk_interrupted', 'talk_speaker_review'] : []],
            ]);
            if ($talk) {
                $talks[] = $section;
            }
        }

        $page = Livewire::actingAs($this->admin)->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Are these three talks separate?')
            ->assertDontSee('Is this a separate talk from the talk');
        $group = collect($page->viewData('checks'))->firstWhere('groupSignature', '!=', null);
        $talks[2]->update(['end_time' => 588, 'duration' => 88]);
        $page->call('confirmSeparateTalks', $run->id, $group['groupSignature']);
        $this->assertContains('structure_talk_interrupted', $talks[0]->refresh()->metadata->reviewFlags);
        $group = collect($page->viewData('checks'))->firstWhere('groupSignature', '!=', null);
        $page->call('confirmSeparateTalks', $run->id, $group['groupSignature']);
        foreach ($talks as $talk) {
            $this->assertSame(['talk_speaker_review'], $talk->refresh()->metadata->reviewFlags);
            $this->assertSame($this->admin->id, $talk->metadata->raw['manual_review']['answers']['separate_talk']['by_user_id']);
        }
    }

    #[Test]
    public function it_merges_a_talk_across_the_reading_that_interrupted_it_in_one_step(): void
    {
        Queue::fake();

        [$service, $run] = $this->workbenchServiceWithRun();

        $talk = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'section_order' => 1,
            'needs_manual_review' => true,
            'start_time' => 204.0,
            'end_time' => 449.0,
            'metadata' => ['review_flags' => [ServiceStructureValidator::FLAG_TALK_INTERRUPTED]],
        ]);
        $reading = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::BibleReading->value,
            'section_order' => 2,
            'start_time' => 449.0,
            'end_time' => 490.0,
        ]);
        $ending = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'section_order' => 3,
            'needs_manual_review' => true,
            'start_time' => 490.0,
            'end_time' => 522.0,
            'metadata' => ['review_flags' => [ServiceStructureValidator::FLAG_TALK_INTERRUPTED]],
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Merge the next talk and what separates it into this talk')
            ->call('initiateInterruptedTalkMerge', $talk->id)
            ->assertSee('Make this talk, the readings and prayers after it, and the next talk one talk?')
            ->call('confirmInterruptedTalkMerge')
            ->assertDispatched('notify', type: 'success', message: 'Talk merged across its interruption.');

        $talk->refresh();
        $this->assertSame(204.0, (float) $talk->start_time);
        $this->assertSame(522.0, (float) $talk->end_time);
        $this->assertDatabaseMissing('service_sections', ['id' => $reading->id]);
        $this->assertDatabaseMissing('service_sections', ['id' => $ending->id]);
    }

    #[Test]
    public function it_splits_a_talk_in_two_at_the_time_the_reviewer_enters(): void
    {
        Queue::fake();

        [$service, $run] = $this->workbenchServiceWithRun();

        $talk = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'section_order' => 1,
            'needs_manual_review' => true,
            'title' => 'Baptismal testimonies',
            'start_time' => 820.0,
            'end_time' => 1198.0,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Split this section at')
            ->set("splitTimes.{$talk->id}", '15:16')
            ->call('splitSection', $talk->id)
            ->assertDispatched('notify', type: 'success', message: 'Section split in two at 15:16.');

        $this->assertSame(916.0, (float) $talk->refresh()->end_time);
        $this->assertDatabaseHas('service_sections', [
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'start_time' => 916.0,
            'end_time' => 1198.0,
        ]);
    }

    #[Test]
    public function a_split_without_a_time_in_seconds_is_refused(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        $talk = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'section_order' => 1,
            'needs_manual_review' => true,
            'start_time' => 820.0,
            'end_time' => 1198.0,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->set("splitTimes.{$talk->id}", 'soon')
            ->call('splitSection', $talk->id)
            ->assertDispatched('notify', type: 'error', message: 'Enter a recording time such as 12:30 or 750 seconds.');

        $this->assertSame(1198.0, (float) $talk->refresh()->end_time);
    }

    #[Test]
    public function workbench_mutating_actions_require_admin(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'needs_manual_review' => true,
        ]);

        $member = User::factory()->create(['is_admin' => false]);

        foreach ([
            fn ($component) => $component->call('saveSection', $section->id),
            fn ($component) => $component->call('confirmSection', $section->id),
            // The confirmMerge() authorization gap from the dashboard must not be copied (C4),
            // and the pending-merge state setters are guarded too.
            fn ($component) => $component->call('initiateMerge', $section->id, $section->id),
            fn ($component) => $component->call('confirmMerge'),
            fn ($component) => $component->call('cancelMerge'),
            fn ($component) => $component->call('initiateInterruptedTalkMerge', $section->id),
            fn ($component) => $component->call('confirmInterruptedTalkMerge'),
            fn ($component) => $component->call('cancelInterruptedTalkMerge'),
            fn ($component) => $component->call('splitSection', $section->id),
            fn ($component) => $component->call('markServiceReviewed', $service->id),
        ] as $invoke) {
            $invoke(
                Livewire::actingAs($member)->test(ShowChurchService::class, ['churchService' => $service])
            )->assertForbidden();
        }
    }

    #[Test]
    public function a_clip_awaiting_replacement_cannot_be_approved_from_the_page(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval,
            'extracted_video_path' => null,
            'extracted_audio_path' => null,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('The clip isn’t ready for publication.')
            ->assertDontSeeHtml('wire:click="approve('.$section->id.')"');
    }

    /**
     * Operator, 17 December, on 692: "I don't understand what I'm supposed to do with this
     * interface". A held song asks its doubt as a question, and its answers publish or adjust it.
     */
    #[Test]
    public function a_held_song_asks_its_doubt_as_a_question_whose_answers_publish_or_adjust_it(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();
        $quiet = $this->heldSong($run, ['song_possible_quiet_introduction']);
        $both = $this->heldSong($run, ['song_boundary_trailing_content', 'song_musical_introduction_moved']);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSeeInOrder(['Play last 20 seconds', 'Is it silent before the singing starts?', 'Yes, it’s silent: publish it', 'No, there’s music: set the start earlier'])
            ->assertSeeInOrder(['Play last 20 seconds', 'Is the clip right?', 'It starts with this song’s introduction, and nothing else.', 'It ends when the song ends.', 'Yes, publish it', 'No, adjust it'])
            ->assertDontSeeHtml('data-questions-left="'.$quiet->id.'"')
            ->assertSeeHtml('wire:click="approve('.$quiet->id.')"')
            ->assertSeeHtml('wire:click="approve('.$both->id.')"')
            ->assertDontSee('Approve for publication');
    }

    #[Test]
    public function a_held_song_flagged_for_review_is_answered_once_and_yes_clears_the_flag_as_it_publishes(): void
    {
        Queue::fake();
        [$service, $run] = $this->workbenchServiceWithRun();
        $song = $this->heldSong($run, ['song_possible_quiet_introduction']);
        Storage::disk('public')->put('sermons/sections/song-1.mp4', 'video');
        Storage::disk('public')->put('sermons/audio/held-song.mp3', 'audio');
        $song->forceFill(['needs_manual_review' => true, 'extracted_audio_path' => 'sermons/audio/held-song.mp3',
            'metadata' => [...$song->metadata->toArray(), 'publication_candidate_extraction' => PublicationCandidateFixture::current(AudioProfile::Music)]])->save();
        $song = PublicationCandidateFixture::recordDigests($song);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertDontSee('This is correct')
            ->assertSeeHtml('x-cloak x-show="edited" class="text-sm text-gray-600">Saving details won’t publish this clip.')
            ->call('approve', $song->id)
            ->assertDispatched('notify', type: 'success', message: 'Section approved and publish job queued.');

        $song->refresh();
        $this->assertSame(ServiceSectionPublicationStatus::Approved, $song->publication_status);
        $this->assertFalse($song->needs_manual_review);
    }

    #[Test]
    public function a_held_song_whose_doubt_timing_cannot_fix_answers_no_by_not_publishing(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();
        $song = $this->heldSong($run, ['song_section_without_song']);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSeeInOrder(['Is the clip a song?', 'Yes, publish it', 'No, don’t publish it'])
            ->assertSeeHtml('wire:click="reject('.$song->id.')"')
            ->assertDontSee('Don’t publish this clip');
    }

    #[Test]
    public function a_pending_talk_asks_its_type_then_says_saving_its_speaker_publishes_it(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();
        $talk = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk,
            'needs_manual_review' => false,
            'extracted_video_path' => 'sermons/sections/talk.mp4',
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('What kind of talk was this?')
            ->assertSee('Save the talk type')
            ->assertDontSee('Who spoke?')
            ->assertDontSee('Saving the speaker publishes the clip');

        $talk->update(['metadata' => ['talk_type' => ['reviewed' => ['value' => 'childrens_talk']]]]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Who spoke?')
            ->assertDontSee('Talk type')
            ->assertSee('Saving the speaker publishes the clip, unless it’s a testimony.')
            ->assertDontSee('Saving details won’t publish this clip.');
    }

    /** @param list<string> $kinds */
    private function heldSong(MediaProcessingLog $run, array $kinds): ServiceSection
    {
        return ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song,
            'extracted_video_path' => 'sermons/sections/song-'.count($kinds).'.mp4',
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'metadata' => ['song_publication_review' => ['decision' => 'review',
                'reasons' => array_map(static fn (string $kind): array => ['kind' => $kind, 'detail' => 'Detail for '.$kind.'.'], $kinds)]],
        ]);
    }

    #[Test]
    public function it_keeps_individual_approval_without_a_batch_approval_button(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song,
            'extracted_video_path' => 'sermons/sections/ready.mp4',
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertDontSee('Approve pending publications')
            ->assertSeeInOrder(['Play last 20 seconds', 'Publish this clip', 'Order of service'])
            ->assertSee('wire:click="approve(', false);

        $this->assertFalse(method_exists(ShowChurchService::class, 'approvePendingPublications'));
    }

    // -------------------------------------------------------------------------
    // Embedded segment confirmation (P3.3)
    // -------------------------------------------------------------------------

    private function pausedRunForService(ChurchService $service): MediaProcessingLog
    {
        Storage::disk('local')->put('livestreams/2026/paused.mp4', 'fake-video');

        return MediaProcessingLog::factory()
            ->livestream()
            ->manualReviewRequired('multiple_qualifying_speech_blocks')
            ->create([
                'source_file_path' => 'livestreams/2026/paused.mp4',
                'extracted_date' => $service->date->toDateString(),
                'extracted_service' => $service->service->value,
            ]);
    }

    #[Test]
    public function a_missing_preached_passage_needs_a_valid_reference_instead_of_a_blind_yes(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();
        $sermon = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id, 'section_type' => ServiceSectionType::Sermon,
            'title' => 'A great joy', 'needs_manual_review' => true, 'confidence' => 1,
            'metadata' => ['review_flags' => ['structure_missing_preached_reading']],
        ]);
        $key = "sectionEdits.{$sermon->id}.sermon_reference";
        Livewire::actingAs($this->admin)->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Which passage was preached?')
            ->assertSee('Save the passage')
            ->assertDontSee('Yes, the passage is right')
            ->set($key, 'Luke 99:1')->call('saveSection', $sermon->id)->assertHasErrors($key)
            ->set($key, 'Luke 2:8-20')->call('saveSection', $sermon->id)->assertHasNoErrors();
        $this->assertSame('Luke 2:8-20', $sermon->refresh()->metadata->raw['sermon_reference']);
        $this->assertFalse($sermon->needs_manual_review);
    }

    #[Test]
    public function a_missing_recording_and_machine_repairs_stay_with_the_operator(): void
    {
        $service = ChurchService::factory()->create(['date' => '2026-06-07', 'service' => SermonService::Morning]);
        $run = $this->pausedRunForService($service);
        $run->update(['source_file_path' => 'missing.mp4']);
        LivestreamSegment::factory()->speech()->create(['media_processing_log_id' => $run->id]);
        $sermon = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id, 'section_type' => ServiceSectionType::Sermon,
            'needs_manual_review' => true, 'confidence' => 1,
            'metadata' => ['review_flags' => ['sermon_text_predates_evidence']],
        ]);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id, 'section_type' => ServiceSectionType::Song,
            'metadata' => ['publication_candidate_extraction_blocked' => ['reason' => 'edge_word_timings_missing']],
        ]);
        Livewire::actingAs($this->admin)->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Restore the source recording')
            ->assertSee('Rebuild the sermon transcript')
            ->assertSee('Regenerate word timings')
            ->assertSee('Review held sermons')
            ->assertDontSee('This is the sermon')
            ->assertDontSee('Does the transcript match')
            ->assertDontSee('All checks complete')
            ->call('confirmSection', $sermon->id);
        $this->assertContains('sermon_text_predates_evidence', $sermon->refresh()->metadata->reviewFlags);
    }

    #[Test]
    public function it_embeds_segment_confirmation_for_runs_paused_on_manual_review(): void
    {
        $service = ChurchService::factory()->create([
            'date' => '2026-06-07',
            'service' => SermonService::Morning,
        ]);

        $run = $this->pausedRunForService($service);

        $speechSegment = LivestreamSegment::factory()->speech()->create([
            'media_processing_log_id' => $run->id,
            'segment_index' => 0,
            'is_sermon_candidate' => true,
        ]);

        LivestreamSegment::factory()->create([
            'media_processing_log_id' => $run->id,
            'segment_index' => 1,
            'classification' => 'song',
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertDontSee('Upload replacement recording')
            ->assertSee('Which part of the recording is the sermon?')
            ->assertSee('This is the sermon')
            ->assertSeeHtml('confirmRunSegment('.$run->id.', '.$speechSegment->id.')');
    }

    #[Test]
    public function it_offers_no_segment_pick_for_a_hold_answered_another_way(): void
    {
        $service = ChurchService::factory()->create([
            'date' => '2026-06-07',
            'service' => SermonService::Morning,
        ]);
        $run = $this->pausedRunForService($service);
        $run->forceFill(['error_message' => 'Resolve the identified sermon sections and uncovered speech before extraction.', 'processing_metadata' => ['manual_review' => [
            'status' => 'required',
            'reason_code' => 'sermon_composition_review',
            'reason_message' => 'Resolve the identified sermon sections and uncovered speech before extraction.',
            'flagged_at' => now()->toIso8601String(),
            'speech_segments' => [],
        ]]])->save();
        $speechSegment = LivestreamSegment::factory()->speech()->create([
            'media_processing_log_id' => $run->id,
            'segment_index' => 0,
            'is_sermon_candidate' => true,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Resolve the identified sermon sections and uncovered speech before extraction.')
            ->assertDontSee('Which part of the recording is the sermon?')
            ->assertDontSee('Pick the correct sermon segment below')
            ->assertDontSeeHtml('confirmRunSegment('.$run->id.', '.$speechSegment->id.')');
    }

    #[Test]
    public function it_confirms_a_sermon_segment_inline_on_the_workbench(): void
    {
        $service = ChurchService::factory()->create([
            'date' => '2026-06-07',
            'service' => SermonService::Morning,
        ]);

        $run = $this->pausedRunForService($service);

        $speechSegment = LivestreamSegment::factory()->speech()->create([
            'media_processing_log_id' => $run->id,
            'segment_index' => 0,
        ]);

        $this->mock(ConfirmLivestreamSermonSegment::class, function ($mock) use ($run, $speechSegment): void {
            $mock->shouldReceive('execute')
                ->once()
                ->with($run->processing_id, $speechSegment->id, \Mockery::type(User::class));
        });

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->call('confirmRunSegment', $run->id, $speechSegment->id)
            ->assertDispatched('notify', type: 'success')
            ->assertNoRedirect();
    }

    #[Test]
    public function it_rejects_segment_confirmation_for_runs_that_do_not_belong_to_the_service(): void
    {
        $service = ChurchService::factory()->create([
            'date' => '2026-06-07',
            'service' => SermonService::Morning,
        ]);

        $otherService = ChurchService::factory()->create([
            'date' => '2026-05-31',
            'service' => SermonService::Morning,
        ]);

        $foreignRun = $this->pausedRunForService($otherService);

        $segment = LivestreamSegment::factory()->speech()->create([
            'media_processing_log_id' => $foreignRun->id,
            'segment_index' => 0,
        ]);

        $this->mock(ConfirmLivestreamSermonSegment::class, function ($mock): void {
            $mock->shouldNotReceive('execute');
        });

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->call('confirmRunSegment', $foreignRun->id, $segment->id)
            ->assertDispatched('notify', type: 'error', message: 'Selected run does not belong to this service.');
    }

    #[Test]
    public function it_rejects_segment_confirmation_when_the_run_is_not_awaiting_review(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        $segment = LivestreamSegment::factory()->speech()->create([
            'media_processing_log_id' => $run->id,
            'segment_index' => 0,
        ]);

        $this->mock(ConfirmLivestreamSermonSegment::class, function ($mock): void {
            $mock->shouldNotReceive('execute');
        });

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->call('confirmRunSegment', $run->id, $segment->id)
            ->assertDispatched('notify', type: 'error', message: 'This run is not awaiting sermon-segment confirmation.');
    }

    #[Test]
    public function confirm_run_segment_requires_admin(): void
    {
        $service = ChurchService::factory()->create([
            'date' => '2026-06-07',
            'service' => SermonService::Morning,
        ]);

        $run = $this->pausedRunForService($service);

        $segment = LivestreamSegment::factory()->speech()->create([
            'media_processing_log_id' => $run->id,
            'segment_index' => 0,
        ]);

        $member = User::factory()->create(['is_admin' => false]);

        Livewire::actingAs($member)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->call('confirmRunSegment', $run->id, $segment->id)
            ->assertForbidden();
    }

    // -------------------------------------------------------------------------
    // Migrated from AdminServiceReviewDashboardTest (P3.4) — the dashboard is
    // retired; these behaviours now live on the workbench.
    // -------------------------------------------------------------------------

    #[Test]
    public function it_renders_review_reason_chips_distinguishing_song_match_types(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        $songItem = ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'type' => 'songs',
            'title' => 'Opening Song',
            'song_id' => null,
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => $songItem->id,
            'section_type' => ServiceSectionType::Song->value,
            'section_order' => 1,
            'title' => 'Unknown Song',
            'needs_manual_review' => true,
            'confidence' => 0.72,
            'song_match_type' => 'unmatched',
            'metadata' => [
                'review_reason' => 'expected_type_mismatch',
                'oos_alignment' => ['song_match_type' => 'unmatched'],
            ],
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'section_order' => 2,
            'title' => 'Inferred Song',
            'needs_manual_review' => true,
            'confidence' => 0.72,
            'song_match_type' => 'inferred',
            'metadata' => [
                'review_reason' => 'song_alignment_inferred',
                'oos_alignment' => ['song_match_type' => 'inferred'],
            ],
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Unknown Song')
            ->assertSee('Manual review')
            ->assertSee('Pending approval')
            ->assertSee('Low confidence')
            ->assertSee('Unmatched song')
            ->assertSee('Inferred song label');
    }

    #[Test]
    public function it_renders_each_review_reason_once_on_the_flow_row_header(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'section_order' => 1,
            'title' => 'Flagged song',
            'needs_manual_review' => true,
            'confidence' => 0.72,
            'metadata' => ['review_reason' => 'structure_low_confidence'],
        ]);

        $html = Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->html();

        $this->assertSame(1, substr_count($html, 'Manual review'));
        $this->assertSame(1, substr_count($html, 'Low confidence'));
        $this->assertStringNotContainsString('Review reason', $html);
    }

    #[Test]
    public function it_does_not_seed_edit_buffers_for_review_rows_created_after_mount(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        $existingSection = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Welcome->value,
            'section_order' => 1,
            'title' => 'Existing review row',
            'needs_manual_review' => true,
        ]);

        $component = Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Existing review row');

        $this->assertArrayHasKey($existingSection->id, $component->get('sectionEdits'));

        $newSection = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Prayer->value,
            'section_order' => 2,
            'title' => 'New review row',
            'needs_manual_review' => true,
        ]);

        $component
            ->call('$refresh')
            ->assertSee('New review row');

        $this->assertArrayNotHasKey($newSection->id, $component->get('sectionEdits'));
        $component->assertSee('Reload review');
    }

    #[Test]
    public function approve_and_reject_actions_update_publication_status_on_the_workbench(): void
    {
        Queue::fake();

        [$service, $run] = $this->workbenchServiceWithRun();

        $approveSection = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Welcome->value,
            'section_order' => 1,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'extracted_video_path' => 'sermons/sections/'.$run->id.'/video.mp4',
            'extracted_audio_path' => 'sermons/audio/section-'.$run->id.'.mp3',
        ]);

        $rejectSection = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Welcome->value,
            'section_order' => 2,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
        ]);

        Storage::disk('public')->put('sermons/sections/'.$run->id.'/video.mp4', 'video');
        Storage::disk('public')->put('sermons/audio/section-'.$run->id.'.mp3', 'audio');

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->call('approve', $approveSection->id)
            ->assertDispatched('notify', type: 'success', message: 'Section approved and publish job queued.')
            ->call('reject', $rejectSection->id)
            ->assertDispatched('notify', type: 'success', message: 'Section rejected.');

        $this->assertSame(ServiceSectionPublicationStatus::Approved, $approveSection->fresh()->publication_status);
        $this->assertSame(ServiceSectionPublicationStatus::Rejected, $rejectSection->fresh()->publication_status);
        Queue::assertPushed(PublishApprovedServiceSection::class);
    }

    #[Test]
    public function requeue_moves_a_rejected_section_back_to_pending_on_the_workbench(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'publication_status' => ServiceSectionPublicationStatus::Rejected->value,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->call('requeue', $section->id)
            ->assertDispatched('notify', type: 'success', message: 'Section moved back to pending approval.');

        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $section->fresh()->publication_status);
    }

    #[Test]
    public function a_rejected_section_with_no_review_flags_still_offers_requeue(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        // Rejection is not a review reason, so this section gets no review
        // panel — but the timeline row must still offer the only path back
        // into the approval queue.
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Welcome->value,
            'church_service_item_id' => null,
            'needs_manual_review' => false,
            'confidence' => 0.98,
            'publication_status' => ServiceSectionPublicationStatus::Rejected->value,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertDontSeeHtml('section-review-panel-'.$section->id)
            ->assertSee('You chose not to publish this clip.')
            ->assertSee('Send for review again');

        config(['media-processing.section_publishing.enabled' => false]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertDontSee('Send for review again');
    }

    #[Test]
    public function save_section_requires_valid_type_and_title(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'needs_manual_review' => true,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->set("sectionEdits.{$section->id}.section_type", 'invalid')
            ->set("sectionEdits.{$section->id}.title", '')
            ->call('saveSection', $section->id)
            ->assertHasErrors(['section_type', 'title', "sectionEdits.{$section->id}.title"]);
    }

    /**
     * Run 1363: the sermon's order-of-service item sat on its prayer and no control could move it.
     */
    #[Test]
    public function a_reviewer_links_a_section_to_its_order_of_service_item(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();
        $run->update(['church_service_id' => $service->id]);
        $item = ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 13,
            'title' => 'The promise of exaltation',
            'section_type' => ServiceSectionType::Sermon->value,
        ]);
        $prayer = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Prayer->value,
            'section_order' => 1,
            'church_service_item_id' => $item->id,
            'needs_manual_review' => true,
        ]);
        $sermon = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'section_order' => 2,
            'title' => 'The promise of exaltation',
            'church_service_item_id' => null,
            'needs_manual_review' => true,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('13. The promise of exaltation (sermon)')
            ->set("sectionEdits.{$sermon->id}.church_service_item_id", (string) $item->id)
            ->call('saveSection', $sermon->id)
            ->assertHasNoErrors();

        $this->assertSame($item->id, $sermon->fresh()->church_service_item_id);
        $this->assertNull($prayer->fresh()->church_service_item_id);
    }

    /**
     * Q12 (1224): the operator listens around the sermon's end on the service screen and sets it.
     * The hold stays, and nothing is queued.
     */
    #[Test]
    public function a_reviewer_sets_a_held_sermons_end_by_ear_on_the_service_screen(): void
    {
        Queue::fake();
        [$service, $run] = $this->workbenchServiceWithRun();
        $run->update(['church_service_id' => $service->id, 'duration' => 5000]);
        $sermon = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'section_order' => 1,
            'start_time' => 2545.22,
            'end_time' => 4007.22,
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => [HoldSectionForContentReview::FLAG]],
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSet('outputEdgeTimes.'.$sermon->id, ['start' => '', 'end' => ''])
            ->assertSee('Where this sermon starts and ends')
            ->assertSee('Section end: 1:06:47.2')
            ->set("outputEdgeTimes.{$sermon->id}.end", '1:06:47.6')
            ->call('setOutputEdge', $sermon->id, 'end')
            ->assertHasNoErrors()
            ->assertSee('Set at 1:06:47.6')
            ->call('checkOutputEdges', $sermon->id)
            ->assertSee('Placed: the next cut ends at 1:06:47.6; the planner alone would use 1:06:47.2.');

        $sermon->refresh();
        $this->assertSame(4007.6, OutputEdgeAnswers::recordsOf($sermon)['end']['time']);
        $this->assertSame($this->admin->id, OutputEdgeAnswers::recordsOf($sermon)['end']['set_by_user_id']);
        $this->assertTrue(HoldSectionForContentReview::isHeld($sermon->metadata->reviewFlags));
        Queue::assertNothingPushed();
    }

    /**
     * V5 (17 December 2026): "Has the problem found in this song been fixed?" never said what the
     * problem was. The page names each live hold's problem, when it was found and what the latest
     * automatic re-check concluded, and leaves cleared holds out.
     */
    #[Test]
    public function a_content_hold_question_names_the_problem_that_was_found(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();
        $run->update(['church_service_id' => $service->id]);
        $song = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'section_order' => 1,
            'start_time' => 1409.0,
            'end_time' => 1623.4,
            'needs_manual_review' => true,
            'metadata' => [
                'review_flags' => [HoldSectionForContentReview::FLAG],
                HoldSectionForContentReview::METADATA_KEY => [
                    [
                        'reason' => 'Clip content is wrong: two songs joined',
                        'evidence' => 'register.json',
                        'held_at' => '2026-09-13T17:34:51+00:00',
                        'recheck_result' => 'The section no longer holds the content the hold was found on, so only a person can say whether it was repaired.',
                    ],
                    [
                        'reason' => 'short_transcript_loop_source_mismatch',
                        'evidence' => 'plan §4.2',
                        'held_at' => '2026-09-20T10:00:00+00:00',
                    ],
                    [
                        'reason' => 'Song clip ends with spoken benediction',
                        'evidence' => 'register.json',
                        'held_at' => '2026-09-14T10:00:00+00:00',
                        'cleared_at' => '2026-10-01T10:00:00+00:00',
                    ],
                ],
            ],
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Has the problem found in this song been fixed?')
            ->assertSeeInOrder([
                'Found 13 September 2026',
                'Clip content is wrong: two songs joined',
                'Latest automatic check: The section no longer holds the content the hold was found on',
                'Found 20 September 2026',
                'The transcript repeats a short phrase that the recording does not contain.',
            ])
            ->assertDontSee('short_transcript_loop_source_mismatch')
            ->assertDontSee('Song clip ends with spoken benediction');

        $this->assertTrue($song->fresh()->needs_manual_review);
    }

    #[Test]
    public function a_songs_edge_panel_names_the_song(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();
        $run->update(['church_service_id' => $service->id, 'duration' => 1800]);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'start_time' => 1570.06,
            'end_time' => 1713.05,
            'needs_manual_review' => true,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Where this song starts and ends')
            ->assertSee('set the time you hear the song start or end')
            ->assertDontSee('Where this sermon starts and ends');
    }

    /**
     * 1008, 17 December ("The UI for the talk end times doesn't really make sense"): its cut was
     * refused because the planner could not tell which first words belong to the talk. The check asks
     * that, shows only the start, and offers no publishing until it is answered.
     */
    #[Test]
    public function a_talk_whose_cut_was_refused_at_its_start_asks_where_it_starts(): void
    {
        Queue::fake();
        [$service, $run, $talk] = $this->talkRefusedAt('start', 601.2);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSeeInOrder(['Where does this talk start?', 'We couldn’t tell which of the first words belong to the talk.', 'Keep it at 10:01.2'])
            ->assertSeeHtml('dusk="output-edge-time-'.$talk->id.'-start"')
            ->assertDontSeeHtml('dusk="output-edge-time-'.$talk->id.'-end"')
            ->assertDontSee('Where should the talk finish?')
            ->assertDontSee('Does the recording end in the right place?')
            ->assertDontSeeHtml('wire:click="approve('.$talk->id.')"')
            ->call('keepOutputEdge', $talk->id, 'start')
            ->assertHasNoErrors();

        $this->assertSame(601.2, OutputEdgeAnswers::recordsOf($talk->fresh())['start']['time']);
    }

    #[Test]
    public function a_talk_whose_cut_was_refused_at_its_end_asks_where_it_ends(): void
    {
        [$service, $run, $talk] = $this->talkRefusedAt('end', 679.5);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSeeInOrder(['Where does this talk end?', 'We couldn’t tell where the talk’s last thought finishes.', 'Keep it at 11:19.5'])
            ->assertSeeHtml('dusk="output-edge-time-'.$talk->id.'-end"')
            ->assertDontSeeHtml('dusk="output-edge-time-'.$talk->id.'-start"');
    }

    /** @return array{0: ChurchService, 1: MediaProcessingLog, 2: ServiceSection} */
    private function talkRefusedAt(string $edge, float $time): array
    {
        [$service, $run] = $this->workbenchServiceWithRun();
        $run->update(['church_service_id' => $service->id, 'duration' => 1800]);
        $talk = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'title' => 'Why Christians need to pray',
            'start_time' => 600.0,
            'end_time' => 680.0,
            'extracted_video_path' => 'sermons/sections/refused-talk.mp4',
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'metadata' => [
                'short_talk_boundary' => ['tail' => ['text' => 'Let us pray.'], 'following_sections' => [['title' => 'Prayer']]],
                'publication_candidate_extraction_blocked' => ['reason' => 'cut_plan_invalid',
                    'plan_violations' => [['kind' => 'edge_unresolved', 'section_ids' => []]]],
            ],
        ]);
        $this->partialMock(CueSafeExtractionPlan::class, function ($mock) use ($edge, $time): void {
            $mock->shouldReceive('forSection')->andReturn(['segments' => [], 'cue_edge_widening' => [[
                'span_index' => 0, 'edge' => $edge, 'original_time' => $edge === 'start' ? 600.0 : 680.0, 'time' => $time,
                'reason' => $edge === 'start' ? EdgeReason::SpokenStartUnresolved->value : EdgeReason::SpokenEndUnresolved->value,
            ]]]);
        });

        return [$service, $run, $talk];
    }

    #[Test]
    public function a_refused_output_edge_is_shown_on_its_field(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();
        $run->update(['church_service_id' => $service->id, 'duration' => 5000]);
        $sermon = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'start_time' => 2545.22,
            'end_time' => 4007.22,
            'needs_manual_review' => true,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->set("outputEdgeTimes.{$sermon->id}.end", '40:00')
            ->call('setOutputEdge', $sermon->id, 'end')
            ->assertHasErrors(["outputEdgeTimes.{$sermon->id}.end"])
            ->assertSee('would leave out the whole last part');

        $this->assertSame([], OutputEdgeAnswers::recordsOf($sermon->fresh()));
    }

    #[Test]
    public function it_blocks_saving_a_section_that_is_no_longer_in_the_review_queue(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'needs_manual_review' => false,
            'confidence' => 0.98,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'section_type' => ServiceSectionType::Welcome->value,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->set("sectionEdits.{$section->id}.section_type", ServiceSectionType::Prayer->value)
            ->set("sectionEdits.{$section->id}.title", 'Updated Title')
            ->call('saveSection', $section->id)
            ->assertDispatched('notify', type: 'error', message: 'Section is no longer awaiting review.');

        $section->refresh();
        $this->assertSame(ServiceSectionType::Welcome, $section->section_type);
        $this->assertNotSame('Updated Title', $section->title);
    }

    #[Test]
    public function it_rejects_merging_sections_from_different_processing_runs(): void
    {
        Queue::fake();

        [$service, $runA] = $this->workbenchServiceWithRun();

        $runB = MediaProcessingLog::factory()->livestream()->completed()->create([
            'extracted_date' => '2026-06-07',
            'extracted_service' => SermonService::Morning->value,
            'sermon_id' => null,
        ]);

        $first = ServiceSection::factory()->create([
            'media_processing_log_id' => $runA->id,
            'section_type' => ServiceSectionType::Song->value,
            'section_order' => 1,
            'needs_manual_review' => true,
            'start_time' => 100.0,
            'end_time' => 107.0,
        ]);

        $second = ServiceSection::factory()->create([
            'media_processing_log_id' => $runB->id,
            'section_type' => ServiceSectionType::Song->value,
            'section_order' => 1,
            'needs_manual_review' => true,
            'start_time' => 107.0,
            'end_time' => 231.0,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->call('initiateMerge', $first->id, $second->id)
            ->call('confirmMerge')
            ->assertDispatched('notify', type: 'error', message: 'Both sections must belong to the same processing run.');

        $this->assertDatabaseHas('service_sections', ['id' => $first->id]);
        $this->assertDatabaseHas('service_sections', ['id' => $second->id]);
    }

    #[Test]
    public function it_rejects_merging_sections_of_different_types(): void
    {
        Queue::fake();

        [$service, $run] = $this->workbenchServiceWithRun();

        $first = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'section_order' => 1,
            'needs_manual_review' => true,
            'start_time' => 100.0,
            'end_time' => 107.0,
        ]);

        $second = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::BibleReading->value,
            'section_order' => 2,
            'needs_manual_review' => true,
            'start_time' => 107.0,
            'end_time' => 231.0,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->call('initiateMerge', $first->id, $second->id)
            ->call('confirmMerge')
            ->assertDispatched('notify', type: 'error', message: 'Both sections must have the same section type.');
    }

    #[Test]
    public function it_rejects_merging_a_published_section(): void
    {
        Queue::fake();

        [$service, $run] = $this->workbenchServiceWithRun();

        $first = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'section_order' => 1,
            'needs_manual_review' => true,
            'start_time' => 100.0,
            'end_time' => 107.0,
            'publication_status' => ServiceSectionPublicationStatus::Published->value,
        ]);

        $second = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'section_order' => 2,
            'needs_manual_review' => true,
            'start_time' => 107.0,
            'end_time' => 231.0,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->call('initiateMerge', $first->id, $second->id)
            ->call('confirmMerge')
            ->assertDispatched('notify', type: 'error', message: 'Published sections cannot be merged.');
    }

    #[Test]
    public function it_rejects_merging_when_another_section_sits_between_the_candidates(): void
    {
        Queue::fake();

        [$service, $run] = $this->workbenchServiceWithRun();

        // church_service_item_id => null throughout: the factory default chains
        // to an unpinned ChurchServiceItem → random-date ChurchService, which can
        // collide on the date+service unique key. These detected sections need no
        // projected-item link for this test.
        $first = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => null,
            'section_type' => ServiceSectionType::Song->value,
            'section_order' => 5,
            'needs_manual_review' => true,
            'start_time' => 100.0,
            'end_time' => 107.0,
        ]);

        // Un-flagged section at order 6 (between the merge candidates by section_order)
        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => null,
            'section_type' => ServiceSectionType::Prayer->value,
            'section_order' => 6,
            'needs_manual_review' => false,
            'start_time' => 300.0,
            'end_time' => 400.0,
        ]);

        // Starts close to $first (gap 1.5s ≤ max 2s) so the gap check passes and
        // the between-sections check triggers instead.
        $third = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => null,
            'section_type' => ServiceSectionType::Song->value,
            'section_order' => 7,
            'needs_manual_review' => true,
            'start_time' => 108.5,
            'end_time' => 244.0,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->call('initiateMerge', $first->id, $third->id)
            ->call('confirmMerge')
            ->assertDispatched('notify', type: 'error', message: 'There are other sections between these two — they cannot be merged.');

        $this->assertDatabaseHas('service_sections', ['id' => $first->id]);
        $this->assertDatabaseHas('service_sections', ['id' => $third->id]);
    }

    #[Test]
    public function it_saves_speaker_edits_for_childrens_talk_sections(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        $preacher = Preacher::factory()->create(['name' => 'Rev Override']);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'title' => "Children's Talk",
            'needs_manual_review' => true,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'extracted_video_path' => 'sermons/sections/speaker-test/video.mp4',
            'extracted_audio_path' => 'sermons/audio/speaker-test.mp3',
            'metadata' => [
                'review_reason' => 'talk_speaker_ambiguous',
                'talk_type' => ['reviewed' => ['value' => 'childrens_talk']],
                'talk_speaker' => [
                    'predicted' => ['outcome' => 'ambiguous', 'preacher_name' => 'Unknown', 'confidence' => 0.5, 'reason' => 'Too close to call.'],
                ],
            ],
        ]);

        Storage::disk('public')->put('sermons/sections/speaker-test/video.mp4', 'video');
        Storage::disk('public')->put('sermons/audio/speaker-test.mp3', 'audio');

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->set("speakerEdits.{$section->id}.speaker_name", $preacher->name)
            ->assertSet("speakerEdits.{$section->id}.preacher_id", (string) $preacher->id)
            ->set("speakerEdits.{$section->id}.preacher_id", (string) $preacher->id)
            ->set("speakerEdits.{$section->id}.speaker_name", '')
            ->call('saveSection', $section->id)
            ->assertDispatched('notify', type: 'success', message: 'Section changes saved.');

        $section->refresh();

        $this->assertFalse($section->needs_manual_review);
        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $section->publication_status);
        $this->assertSame('Rev Override', $section->metadata['talk_speaker']['reviewed']['preacher_name'] ?? null);
    }

    #[Test]
    public function the_talk_speaker_picker_only_lists_plausible_active_speakers(): void
    {
        [$service, $run] = $this->workbenchServiceWithRun();

        $includedPreacher = Preacher::factory()->create(['name' => 'Rev Suitable Speaker']);
        $inactivePreacher = Preacher::factory()->inactive()->create(['name' => 'Inactive Speaker']);

        foreach (['081A', 'God Is With Us', 'Palm Sunday', 'The Gospel Of John'] as $name) {
            Preacher::factory()->create(['name' => $name]);
        }

        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'title' => "Children's Talk",
            'needs_manual_review' => true,
            'metadata' => ['review_reason' => 'talk_speaker_no_match', 'talk_type' => ['reviewed' => ['value' => 'childrens_talk']]],
        ]);

        $html = Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->html();

        $this->assertStringContainsString('Rev Suitable Speaker', $html);
        $this->assertStringContainsString('Who spoke?', $html);
        $this->assertStringContainsString('Choose a suggestion, pick from the list, or type the speaker’s name.', $html);

        foreach ([$inactivePreacher->name, '081A', 'God Is With Us', 'Palm Sunday', 'The Gospel Of John'] as $excludedName) {
            $this->assertStringNotContainsString($excludedName, $html);
        }
    }

    #[Test]
    public function it_hides_publication_affordances_when_section_publishing_is_disabled(): void
    {
        config(['media-processing.section_publishing.enabled' => false]);

        [$service, $run] = $this->workbenchServiceWithRun();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'needs_manual_review' => true,
        ]);

        Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $service])
            ->assertDontSee('Approve all pending publications')
            ->assertDontSeeHtml('wire:click="approve('.$section->id.')"');
    }

    /**
     * Review question redesign step 3: a talk check plays its introduction and opening words from
     * the archived recording instead of leaving the reviewer to seek through the clip.
     */
    #[Test]
    public function a_talk_check_plays_its_introduction_and_opening_words_from_the_recording(): void
    {
        $section = $this->talkCheckWithTranscript(withRecording: true);

        $html = Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $this->serviceForTalkCheck])
            ->html();

        $this->assertStringContainsString('data-section-check-previews="'.$section->id.'"', $html);
        $this->assertStringContainsString('data-ensemble-preview="opening"', $html);
        $this->assertStringContainsString('Its introduction and opening words', $html);
        $this->assertStringNotContainsString('Highlighted words fall between the possible answers.', $html);
        $this->assertStringContainsString('Andy is going to come and tell us about the mission.', $html);
        $this->assertStringNotContainsString('Much later in the talk.', $html);
        $this->assertStringContainsString(route('admin.recordings.service-audio', $section->processingLog), $html);
        $this->assertStringContainsString('The clip as it will be published', $html);
    }

    #[Test]
    public function a_talk_check_without_the_archived_recording_shows_the_words_but_cannot_play_them(): void
    {
        $section = $this->talkCheckWithTranscript(withRecording: false);

        $html = Livewire::actingAs($this->admin)
            ->test(ShowChurchService::class, ['churchService' => $this->serviceForTalkCheck])
            ->html();

        $this->assertStringContainsString('data-section-check-previews="'.$section->id.'"', $html);
        $this->assertStringContainsString('Andy is going to come and tell us about the mission.', $html);
        $this->assertStringContainsString('There’s no recording to play for this part of the service. Judge from the transcript.', $html);
        $this->assertStringNotContainsString('data-ensemble-play="opening"', $html);
    }

    private ChurchService $serviceForTalkCheck;

    private function talkCheckWithTranscript(bool $withRecording): ServiceSection
    {
        Storage::fake('local');
        config()->set('media-processing.storage.transcript_disk', 'local');
        Storage::disk('local')->put('service-transcripts/run.json', json_encode(['cues' => [
            ['start' => 584.0, 'end' => 590.0, 'text' => 'Andy is going to come and tell us about the mission.'],
            ['start' => 600.0, 'end' => 610.0, 'text' => 'Good morning everyone.'],
            ['start' => 700.0, 'end' => 710.0, 'text' => 'Much later in the talk.'],
        ], 'duration' => 1800.0], JSON_THROW_ON_ERROR));

        [$service, $run] = $this->workbenchServiceWithRun();
        $this->serviceForTalkCheck = $service;
        $run->forceFill(['processing_metadata' => [
            'service_transcript_path' => 'service-transcripts/run.json',
            ...($withRecording ? ['service_artifacts' => [['kind' => 'audio', 'disk' => 'local', 'path' => 'service-audio/run.m4a']]] : []),
        ]])->save();

        return ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'title' => 'Mission update',
            'start_time' => 600.0,
            'end_time' => 900.0,
            'needs_manual_review' => true,
        ]);
    }

    #[Test]
    public function admin_can_edit_a_manual_service_and_reorder_add_and_remove_items(): void
    {
        $this->actingAs($this->admin);

        $service = ChurchService::factory()->create([
            'date' => '2026-05-10',
            'service' => SermonService::Evening,
            'source' => 'openlp',
            'original_filename' => '2026-05-10 PM.osz',
            'needs_review' => true,
            'import_metadata' => [
                'confidence_score' => 1.0,
                'warnings' => [],
            ],
        ]);

        ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'type' => 'custom',
            'source' => 'manual',
            'title' => 'Welcome',
            'source_title' => 'Welcome',
            'openlp_search_title' => null,
            'metadata' => ['section_type' => ServiceSectionType::Welcome->value],
        ]);

        ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 2,
            'type' => 'custom',
            'title' => 'Opening Prayer',
            'metadata' => ['section_type' => ServiceSectionType::Prayer->value],
        ]);

        ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 3,
            'type' => 'custom',
            'title' => 'Sermon',
            'metadata' => ['section_type' => ServiceSectionType::Sermon->value],
        ]);

        $song = Song::factory()->create([
            'title' => 'Closing Song',
            'canonical_key' => 'closing song',
        ]);

        $component = Livewire::test(ShowChurchService::class, ['churchService' => $service])
            ->call('startEditingOrderOfService')
            ->assertSet('form.items.0.section_type', ServiceSectionType::Welcome->value)
            ->assertSet('form.items.1.section_type', ServiceSectionType::Prayer->value)
            ->call('moveItemDown', 0)
            ->call('removeItem', 2)
            ->set('form.items.1.title', 'Welcome and Notices')
            ->call('addItem')
            ->set('form.items.2.section_type', ServiceSectionType::Song->value)
            ->set('form.items.2.title', 'Closing')
            ->assertSee('Closing Song')
            ->call('selectSong', 2, $song->id)
            ->call('save');

        $service->refresh();
        $service->load(['items' => fn ($query) => $query->orderBy('position')->orderBy('id')]);

        $component->assertNoRedirect();

        $this->assertSame('manual', $service->source);
        $this->assertFalse($service->needs_review);
        $this->assertSame('2026-05-10 PM.osz', $service->original_filename);
        $this->assertSame(3, $service->items->count());
        $this->assertSame('Opening Prayer', $service->items[0]->title);
        $this->assertSame(ServiceSectionType::Prayer, $service->items[0]->section_type);
        $this->assertArrayNotHasKey('section_type', $service->items[0]->metadata ?? []);
        $this->assertSame('Welcome and Notices', $service->items[1]->title);
        $this->assertSame(ServiceSectionType::Welcome, $service->items[1]->section_type);
        $this->assertArrayNotHasKey('section_type', $service->items[1]->metadata ?? []);
        $this->assertSame('Closing Song', $service->items[2]->title);
        $this->assertSame($song->id, $service->items[2]->song_id);
        $this->assertDatabaseMissing('church_service_items', [
            'church_service_id' => $service->id,
            'title' => 'Sermon',
            'deleted_at' => null,
        ]);
    }

    #[Test]
    public function manual_item_edits_dispatch_reconciliation_for_matching_processed_livestreams(): void
    {
        Queue::fake();
        $this->actingAs($this->admin);

        $service = ChurchService::factory()->create([
            'date' => '2026-05-17',
            'service' => SermonService::Morning,
            'source' => 'manual',
        ]);

        ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'type' => 'custom',
            'source' => 'manual',
            'title' => 'Welcome',
            'source_title' => 'Welcome',
            'openlp_search_title' => null,
            'metadata' => ['section_type' => ServiceSectionType::Welcome->value],
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->completed()->create([
            'extracted_date' => '2026-05-17',
            'extracted_service' => SermonService::Morning->value,
        ]);

        Livewire::test(ShowChurchService::class, ['churchService' => $service])
            ->call('startEditingOrderOfService')
            ->set('form.items.0.title', 'Welcome and Notices')
            ->call('save')
            ->assertNoRedirect();

        Queue::assertPushed(
            ReconcileServiceSections::class,
            fn (ReconcileServiceSections $job): bool => $job->processingLogId() === $processingLog->id
                && $job->churchServiceId() === $service->id
        );

        $processingLog->refresh();
        $this->assertSame(
            'church_service_canonical_list_changed',
            $processingLog->processing_metadata['reconciliation_triggers'][0]['event'] ?? null
        );
        $this->assertSame(
            'manual',
            $processingLog->processing_metadata['reconciliation_triggers'][0]['source'] ?? null
        );
    }

    #[Test]
    public function no_op_manual_save_does_not_emit_a_canonical_list_changed_event(): void
    {
        Event::fake([ChurchServiceCanonicalListChanged::class]);
        $this->actingAs($this->admin);

        $service = ChurchService::factory()->create([
            'date' => '2026-05-24',
            'service' => SermonService::Evening,
            'source' => 'manual',
        ]);

        ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'type' => 'custom',
            'source' => 'manual',
            'title' => 'Welcome',
            'source_title' => 'Welcome',
            'openlp_search_title' => null,
            'metadata' => ['section_type' => ServiceSectionType::Welcome->value],
        ]);

        Livewire::test(ShowChurchService::class, ['churchService' => $service])
            ->call('startEditingOrderOfService')
            ->call('save')
            ->assertNoRedirect();

        Event::assertNotDispatched(ChurchServiceCanonicalListChanged::class);
    }

    #[Test]
    public function editing_an_existing_service_names_a_linked_song_whose_title_differs(): void
    {
        $this->actingAs($this->admin);

        $song = Song::factory()->create([
            'title' => 'Holy Spirit, living breath of God',
            'canonical_key' => 'holy spirit living breath of god',
        ]);

        $service = ChurchService::factory()->create([
            'date' => '2026-07-12',
            'service' => SermonService::Morning,
        ]);

        ChurchServiceItem::factory()->song()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'source' => ChurchServiceItemSource::Email->value,
            'title' => 'NIP ‘Holy, Spirit, living breath of God’',
            'source_title' => 'NIP ‘Holy, Spirit, living breath of God’',
            'openlp_search_title' => null,
            'song_id' => $song->id,
        ]);

        Livewire::test(ShowChurchService::class, ['churchService' => $service])
            ->call('startEditingOrderOfService')
            ->assertSee('Linked song: Holy Spirit, living breath of God')
            // This row predates title cleaning, so its title and its raw line are the same
            // string — there is nothing for a provenance line to add.
            ->assertDontSee('From the order of service');
    }

    #[Test]
    public function show_component_displays_items_and_import_warnings(): void
    {
        $this->actingAs($this->admin);

        $service = ChurchService::factory()->create([
            'date' => '2026-02-22',
            'service' => SermonService::Morning,
            'needs_review' => true,
            'import_metadata' => [
                'confidence_score' => 0.4,
                'parse_method' => 'upload_filename',
                'filename_mismatch' => true,
                'warnings' => ['Upload filename and embedded .osj filename identities do not match.'],
            ],
        ]);

        $song = Song::factory()->create([
            'title' => 'Opening Hymn',
            'canonical_key' => 'opening hymn@',
        ]);

        ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 2,
            'type' => 'custom',
            'title' => 'Closing Prayer',
        ]);

        ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'type' => 'songs',
            'title' => 'Opening Hymn',
            'song_id' => $song->id,
        ]);

        Livewire::test(ShowChurchService::class, ['churchService' => $service])
            ->assertSeeInOrder(['Opening Hymn', 'Closing Prayer'])
            ->assertSee('Upload filename and embedded .osj filename identities do not match.')
            ->assertSee('40%');
    }

    #[Test]
    public function show_component_displays_classified_sections_for_related_livestream_runs(): void
    {
        $this->actingAs($this->admin);

        $service = $this->churchServiceScenario()
            ->state([
                'date' => '2026-02-22',
                'service' => SermonService::Morning,
            ])
            ->create();

        $item = ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'type' => 'custom',
            'title' => 'Service Opening',
        ]);

        $matchingRun = $this->processingLogScenario()
            ->as(MediaType::Livestream)
            ->state([
                'extracted_date' => '2026-02-22',
                'extracted_service' => SermonService::Morning,
            ])
            ->create();

        $nonMatchingRun = $this->processingLogScenario()
            ->as(MediaType::Livestream)
            ->state([
                'extracted_date' => '2026-02-23',
                'extracted_service' => SermonService::Morning,
            ])
            ->create();

        $this->serviceSectionScenario()
            ->forProcessingLog($matchingRun)
            ->forChurchServiceItem($item)
            ->type(ServiceSectionType::Song)
            ->needsManualReview()
            ->state([
                'section_order' => 2,
                'title' => 'Closing Song',
                'start_time' => 120.0,
                'end_time' => 360.0,
                'duration' => 240.0,
                'status' => ServiceSectionStatus::Identified,
                'source_segment_ids' => [3],
                'metadata' => [
                    'confidence_level' => 'low',
                    'review_reason' => 'expected_type_mismatch',
                ],
                'publication_status' => ServiceSectionPublicationStatus::PendingApproval,
            ])
            ->create();

        $this->serviceSectionScenario()
            ->forProcessingLog($matchingRun)
            ->forChurchServiceItem($item)
            ->type(ServiceSectionType::Welcome)
            ->state([
                'section_order' => 1,
                'title' => 'Welcome',
                'start_time' => 0.0,
                'end_time' => 120.0,
                'duration' => 120.0,
                'status' => ServiceSectionStatus::Identified,
                'source_segment_ids' => [1],
                'metadata' => [
                    'confidence_level' => 'high',
                ],
                'publication_status' => ServiceSectionPublicationStatus::Published,
            ])
            ->create();

        $this->serviceSectionScenario()
            ->forProcessingLog($nonMatchingRun)
            ->forChurchServiceItem($item)
            ->state([
                'title' => 'Should Not Appear',
            ])
            ->create();

        Livewire::test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Service record')
            ->assertSee($matchingRun->processing_id)
            ->assertDontSee($nonMatchingRun->processing_id)
            ->assertSeeInOrder(['Welcome', 'Closing Song'])
            ->assertDontSee('expected type mismatch')
            ->assertSee('Published')
            ->assertSee('Pending Approval');
    }

    #[Test]
    public function show_component_displays_processing_timelines_for_related_livestream_runs(): void
    {
        $this->actingAs($this->admin);

        $service = ChurchService::factory()->create([
            'date' => '2026-03-01',
            'service' => SermonService::Morning,
        ]);

        $run = MediaProcessingLog::factory()->livestream()->completed()->create([
            'extracted_date' => '2026-03-01',
            'extracted_service' => SermonService::Morning->value,
        ]);

        SermonProcessingStep::factory()->create([
            'processing_id' => $run->processing_id,
            'step' => ChurchServiceProcessingTimeline::TRANSCRIBE_FULL_SERVICE,
            'status' => 'completed',
            'message' => 'Stored full-service transcript',
            'started_at' => now()->subMinutes(30),
            'completed_at' => now()->subMinutes(29),
        ]);

        SermonProcessingStep::factory()->create([
            'processing_id' => $run->processing_id,
            'step' => ChurchServiceProcessingTimeline::DETECT_SERVICE_STRUCTURE,
            'status' => 'failed',
            'message' => 'Transcript API timeout',
            'started_at' => now()->subMinutes(28),
            'completed_at' => now()->subMinutes(27)->subSeconds(30),
        ]);

        SermonProcessingStep::factory()->create([
            'processing_id' => $run->processing_id,
            'step' => ChurchServiceProcessingTimeline::PROJECT_LIVESTREAM_SERVICE_STRUCTURE,
            'status' => 'skipped',
            'message' => 'No sections available for transcript classification',
            'started_at' => now()->subMinutes(27),
            'completed_at' => now()->subMinutes(27),
        ]);

        Livewire::test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Technical processing details')
            ->assertSee('Recorded processing steps')
            ->assertSeeInOrder([
                'Transcribe full service',
                'Detect service structure',
                'Project service structure',
            ])
            ->assertSee('1m 00s')
            ->assertSee('30s')
            ->assertSee('Transcript API timeout')
            ->assertSee('Skipped')
            ->assertSee('Failed')
            ->assertDontSee('No step log recorded for this older run.');
    }

    #[Test]
    public function show_component_displays_planned_only_list_when_no_livestream_runs_exist(): void
    {
        $this->actingAs($this->admin);

        $service = ChurchService::factory()->create([
            'date' => '2026-05-01',
            'service' => SermonService::Morning,
        ]);

        ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'type' => 'custom',
            'title' => 'Opening Prayer',
            'source' => ChurchServiceItemSource::Email,
        ]);

        Livewire::test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Service record')
            ->assertSee('Plan imported from an email')
            ->assertSee('Opening Prayer')
            ->assertDontSee('Other uploads');
    }

    #[Test]
    public function show_component_displays_unified_timeline_with_matched_sections(): void
    {
        $this->actingAs($this->admin);

        $service = ChurchService::factory()->create([
            'date' => '2026-05-08',
            'service' => SermonService::Morning,
        ]);

        $item = ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'type' => 'custom',
            'title' => 'Notices',
            'source' => ChurchServiceItemSource::OpenLp,
        ]);

        $run = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2026-05-08',
            'extracted_service' => SermonService::Morning,
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::Notices->value,
            'section_order' => 1,
            'title' => 'Notices',
            'start_time' => 300.0,
            'end_time' => 420.0,
            'metadata' => [],
        ]);

        Livewire::test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Service record')
            ->assertSee('Notices')
            ->assertSee('Matches plan')
            ->assertSee('5:00')
            ->assertSee('7:00');
    }

    #[Test]
    public function show_component_shows_mismatch_row_with_expected_and_detected_values(): void
    {
        $this->actingAs($this->admin);

        $service = ChurchService::factory()->create([
            'date' => '2026-05-15',
            'service' => SermonService::Morning,
        ]);

        $item = ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'type' => 'custom',
            'title' => 'Planned Sermon',
        ]);

        $run = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2026-05-15',
            'extracted_service' => SermonService::Morning,
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::Song->value,
            'section_order' => 1,
            'title' => 'Detected Song',
            'start_time' => 0.0,
            'end_time' => 60.0,
            'metadata' => [
                'oos_alignment' => [
                    'mismatch_reason' => 'type_mismatch',
                    'expected_item_id' => $item->id,
                    'expected_item_title' => 'Planned Sermon',
                    'expected_section_type' => ServiceSectionType::Sermon->value,
                ],
            ],
        ]);

        Livewire::test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Planned Sermon')
            ->assertSee('Detected Song')
            ->assertSee('Mismatch')
            ->assertSee('Type mismatch');
    }

    #[Test]
    public function show_component_shows_unplanned_sections_in_timeline(): void
    {
        $this->actingAs($this->admin);

        $service = ChurchService::factory()->create([
            'date' => '2026-05-22',
            'service' => SermonService::Morning,
        ]);

        $run = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2026-05-22',
            'extracted_service' => SermonService::Morning,
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => null,
            'section_type' => ServiceSectionType::Other->value,
            'section_order' => 1,
            'title' => 'Unplanned Section',
            'start_time' => 0.0,
            'end_time' => 60.0,
            'metadata' => [],
        ]);

        Livewire::test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Unplanned Section')
            ->assertSee('Recording only')
            ->assertDontSee('Not in plan');
    }

    #[Test]
    public function show_component_shows_archived_planned_context_for_soft_deleted_items(): void
    {
        $this->actingAs($this->admin);

        $service = ChurchService::factory()->create([
            'date' => '2026-05-29',
            'service' => SermonService::Morning,
        ]);

        $item = ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'title' => 'Deleted Item',
        ]);
        $item->delete();

        $run = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2026-05-29',
            'extracted_service' => SermonService::Morning,
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::Other->value,
            'section_order' => 1,
            'start_time' => 0.0,
            'end_time' => 60.0,
            'metadata' => [],
        ]);

        Livewire::test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Deleted Item')
            ->assertSee('Matches plan');
    }

    #[Test]
    public function show_component_does_not_display_merge_panel_when_no_pending_merge(): void
    {
        $this->actingAs($this->admin);

        $service = $this->churchServiceScenario()
            ->state([
                'date' => '2026-03-23',
                'service' => SermonService::Morning,
                'needs_review' => true,
            ])
            ->create();

        Livewire::test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('The plan is correct');
    }

    #[Test]
    public function show_component_renders_the_pipeline_stepper(): void
    {
        $this->actingAs($this->admin);

        $service = ChurchService::factory()->create([
            'date' => '2026-05-08',
            'service' => SermonService::Morning,
            'needs_review' => false,
        ]);

        ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'type' => 'custom',
            'title' => 'Welcome',
        ]);

        MediaProcessingLog::factory()->livestream()->completed()->create([
            'extracted_date' => '2026-05-08',
            'extracted_service' => SermonService::Morning,
            'sermon_id' => null,
        ]);

        Livewire::test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Ready')
            ->assertDontSeeHtml('aria-label="Pipeline progress"');
    }

    #[Test]
    public function an_existing_audited_song_link_is_loaded_as_inferred_without_an_explicit_marker(): void
    {
        $this->actingAs($this->admin);

        $song = Song::factory()->create();
        $service = ChurchService::factory()->create([
            'date' => '2026-07-26',
            'service' => SermonService::Morning,
        ]);
        ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'type' => 'songs',
            'section_type' => ServiceSectionType::Song,
            'title' => $song->title,
            'song_id' => $song->id,
            'metadata' => ['song_link' => ['match_type' => 'fuzzy', 'confidence' => 0.9]],
        ]);
        ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 2,
            'type' => 'songs',
            'section_type' => ServiceSectionType::Song,
            'title' => $song->title,
            'song_id' => $song->id,
            'metadata' => [
                'song_link' => ['match_type' => 'fuzzy', 'confidence' => 0.9],
                'linked_song_canonical_key' => $song->canonical_key,
            ],
        ]);

        Livewire::test(ShowChurchService::class, ['churchService' => $service])
            ->assertSet('form.items.0.inferred_song_link', true)
            ->assertSet('form.items.1.inferred_song_link', false);
    }
}
