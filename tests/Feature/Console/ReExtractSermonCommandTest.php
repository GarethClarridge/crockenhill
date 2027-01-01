<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Actions\HoldSectionForContentReview;
use App\Actions\ServiceReview\AnswerServiceStructureEnsembleQuestion;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Jobs\CleanupTemporaryFiles;
use App\Jobs\DetectServiceStructure;
use App\Jobs\TranscribeFullService;
use App\Jobs\TranscribeOutputEdges;
use App\Models\LivestreamSegment;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\Media\Video\VideoStorageService;
use App\Services\Sermon\SermonExtractionPlanResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReExtractSermonCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['media-processing.storage.temp_disk' => 'local']);
    }

    #[Test]
    public function it_reports_the_span_change_without_dispatching_on_a_dry_run(): void
    {
        Bus::fake();

        $log = $this->completedRunWithTrailingPrayer();

        $this->artisan('sermons:re-extract', ['processing_id' => $log->processing_id, '--dry-run' => true])
            ->expectsOutputToContain('2260.0')
            ->assertExitCode(0);

        Bus::assertNothingDispatched();
    }

    #[Test]
    public function apply_answers_previews_on_a_dry_run_and_writes_nothing(): void
    {
        Bus::fake();
        $log = $this->completedRunWithTrailingPrayer();
        $this->mock(AnswerServiceStructureEnsembleQuestion::class, function (MockInterface $answers): void {
            $answers->shouldReceive('previewRecorded')->once()->andReturn($this->preview());
            $answers->shouldNotReceive('applyRecorded');
        });

        $this->artisan('sermons:re-extract', ['processing_id' => $log->processing_id, '--apply-answers' => true, '--dry-run' => true])
            ->expectsOutputToContain('630.0s - 2100.0s')
            ->expectsOutputToContain('the answers were not written')
            ->assertExitCode(0);

        Bus::assertNothingDispatched();
    }

    #[Test]
    public function apply_answers_refuses_when_cut_media_of_another_section_would_be_deleted(): void
    {
        Bus::fake();
        $log = $this->completedRunWithTrailingPrayer();
        $this->mock(AnswerServiceStructureEnsembleQuestion::class, function (MockInterface $answers): void {
            $answers->shouldReceive('previewRecorded')->once()->andReturn($this->preview(losing: [
                ['id' => 77, 'section_type' => 'song', 'start_time' => 2400.0, 'end_time' => 2500.0],
            ]));
            $answers->shouldNotReceive('applyRecorded');
        });

        $this->artisan('sermons:re-extract', ['processing_id' => $log->processing_id, '--apply-answers' => true, '--yes' => true])
            ->expectsOutputToContain('Would lose: section 77')
            ->assertExitCode(1);

        Bus::assertNothingDispatched();
    }

    #[Test]
    public function apply_answers_refuses_answers_that_fail_validation(): void
    {
        Bus::fake();
        $log = $this->completedRunWithTrailingPrayer();
        $this->mock(AnswerServiceStructureEnsembleQuestion::class, function (MockInterface $answers): void {
            $answers->shouldReceive('previewRecorded')->once()->andReturn($this->preview(passes: false));
            $answers->shouldNotReceive('applyRecorded');
        });

        $this->artisan('sermons:re-extract', ['processing_id' => $log->processing_id, '--apply-answers' => true, '--yes' => true])
            ->expectsOutputToContain('do not pass structural validation')
            ->assertExitCode(1);

        Bus::assertNothingDispatched();
    }

    #[Test]
    public function apply_answers_writes_the_sections_then_re_cuts_on_one_confirmation(): void
    {
        Bus::fake();
        $log = $this->completedRunWithTrailingPrayer();
        $this->mock(AnswerServiceStructureEnsembleQuestion::class, function (MockInterface $answers): void {
            $answers->shouldReceive('previewRecorded')->once()->andReturn($this->preview());
            $answers->shouldReceive('applyRecorded')->once()->andReturn(['sections_synced' => true]);
        });

        $this->artisan('sermons:re-extract', ['processing_id' => $log->processing_id, '--apply-answers' => true])
            ->expectsConfirmation('Write these sections from the recorded answers, then re-cut and republish the sermon?', 'yes')
            ->expectsOutputToContain('Re-extraction dispatched')
            ->assertExitCode(0);

        Bus::assertDispatched(TranscribeOutputEdges::class);
    }

    #[Test]
    public function apply_answers_dry_run_carries_on_to_the_plan_and_names_what_the_answers_change(): void
    {
        Bus::fake();
        $log = $this->completedRunWithTrailingPrayer();
        $sermonId = (int) $log->serviceSections()->where('section_type', ServiceSectionType::Sermon->value)->value('id');
        $prayerId = (int) $log->serviceSections()->where('section_type', ServiceSectionType::Prayer->value)->value('id');
        $this->mock(AnswerServiceStructureEnsembleQuestion::class, function (MockInterface $answers): void {
            $answers->shouldReceive('previewRecorded')->once()->andReturn($this->preview());
            $answers->shouldNotReceive('applyRecorded');
        });

        $this->artisan('sermons:re-extract', ['processing_id' => $log->processing_id, '--apply-answers' => true, '--dry-run' => true])
            ->expectsOutputToContain("replace section {$prayerId} prayer 2110.0s - 2260.0s")
            ->expectsOutputToContain('Planned:')
            ->expectsOutputToContain("Sermon {$sermonId} (630.0s - 2100.0s) → Prayer {$prayerId}")
            ->expectsOutputToContain("the answers replace section(s) {$prayerId} that it cuts from")
            ->assertExitCode(0);

        Bus::assertNothingDispatched();
        $this->assertSame(2, $log->serviceSections()->count());
    }

    #[Test]
    public function apply_answers_dry_run_warns_when_the_answers_replace_a_section_the_plan_cuts_from(): void
    {
        Bus::fake();
        $log = $this->completedRunWithTrailingPrayer();
        $sermonId = (int) $log->serviceSections()->where('section_type', ServiceSectionType::Sermon->value)->value('id');
        $this->mock(AnswerServiceStructureEnsembleQuestion::class, function (MockInterface $answers): void {
            $answers->shouldReceive('previewRecorded')->once()->andReturn([
                ...$this->preview(),
                'structure' => ['sections' => [
                    ['type' => 'sermon', 'start_time' => 640.0, 'end_time' => 2100.0],
                    ['type' => 'prayer', 'start_time' => 2110.0, 'end_time' => 2260.0],
                ]],
            ]);
            $answers->shouldNotReceive('applyRecorded');
        });

        $this->artisan('sermons:re-extract', ['processing_id' => $log->processing_id, '--apply-answers' => true, '--dry-run' => true])
            ->expectsOutputToContain('add sermon 640.0s - 2100.0s')
            ->expectsOutputToContain("the answers replace section(s) {$sermonId} that it cuts from")
            ->assertExitCode(0);

        Bus::assertNothingDispatched();
    }

    /** 1164 (12-10): the real run wrote the answered sections before finding no source to cut from. */
    #[Test]
    public function apply_answers_refuses_a_missing_source_before_writing_any_section(): void
    {
        Bus::fake();
        $log = $this->completedRunWithTrailingPrayer(withSource: false);
        $this->mock(AnswerServiceStructureEnsembleQuestion::class, function (MockInterface $answers): void {
            $answers->shouldNotReceive('previewRecorded');
            $answers->shouldNotReceive('applyRecorded');
        });

        $this->artisan('sermons:re-extract', ['processing_id' => $log->processing_id, '--apply-answers' => true, '--yes' => true])
            ->expectsOutputToContain('source media for this run is gone')
            ->expectsOutputToContain('Nothing was changed')
            ->assertExitCode(1);

        Bus::assertNothingDispatched();
    }

    #[Test]
    public function apply_answers_dry_run_fails_on_a_missing_source(): void
    {
        Bus::fake();
        $log = $this->completedRunWithTrailingPrayer(withSource: false);
        $this->mock(AnswerServiceStructureEnsembleQuestion::class, function (MockInterface $answers): void {
            $answers->shouldNotReceive('previewRecorded');
            $answers->shouldNotReceive('applyRecorded');
        });

        $this->artisan('sermons:re-extract', ['processing_id' => $log->processing_id, '--apply-answers' => true, '--dry-run' => true])
            ->expectsOutputToContain('source media for this run is gone')
            ->assertExitCode(1);
    }

    #[Test]
    public function apply_answers_says_the_sections_were_written_when_the_plan_then_stops(): void
    {
        Bus::fake();
        $log = $this->completedRunWithTrailingPrayer();
        $this->mock(AnswerServiceStructureEnsembleQuestion::class, function (MockInterface $answers): void {
            $answers->shouldReceive('previewRecorded')->once()->andReturn($this->preview());
            $answers->shouldReceive('applyRecorded')->once()->andReturn(['sections_synced' => true]);
        });
        $this->mock(SermonExtractionPlanResolver::class, function (MockInterface $resolver): void {
            $resolver->shouldReceive('resolve')->andReturn([
                'mode' => 'single_span', 'source' => 'service_sections', 'segments' => [['start_time' => 630.0, 'end_time' => 2100.0]],
                'metadata' => ['strategy' => 'identified_sections', 'requires_review' => true, 'reason' => 'sermon_edge_unresolved', 'selected_section_ids' => []],
            ]);
        });

        $this->artisan('sermons:re-extract', ['processing_id' => $log->processing_id, '--apply-answers' => true, '--yes' => true])
            ->expectsOutputToContain('requires review (sermon_edge_unresolved)')
            ->expectsOutputToContain('were written to the sections; nothing was re-cut')
            ->assertExitCode(1);

        Bus::assertNothingDispatched();
    }

    /** 1164's reading-plus-sermon cut read as a change because only the sermon's own start was shown. */
    #[Test]
    public function a_dry_run_lists_every_segment_of_a_joined_plan_and_of_the_recorded_cut(): void
    {
        Bus::fake();
        $log = $this->completedRunWithTrailingPrayer();
        $log->forceFill([
            'sermon_start_time' => 630.0,
            'processing_metadata' => [
                ...($log->processing_metadata?->toArray() ?? []),
                'sermon_extraction_plan' => ['segments' => [
                    ['start_time' => 500.0, 'end_time' => 600.0],
                    ['start_time' => 630.0, 'end_time' => 2100.0],
                ]],
            ],
        ])->save();
        $ids = $log->serviceSections()->orderBy('start_time')->pluck('id')->all();
        $this->mock(SermonExtractionPlanResolver::class, function (MockInterface $resolver) use ($ids): void {
            $resolver->shouldReceive('resolve')->andReturn([
                'mode' => 'concat_spans', 'source' => 'service_sections',
                'segments' => [['start_time' => 500.0, 'end_time' => 600.0], ['start_time' => 630.0, 'end_time' => 2100.0]],
                'metadata' => ['strategy' => 'identified_sections', 'requires_review' => false, 'reason' => null, 'selected_section_ids' => [$ids[0]]],
            ]);
        });

        $this->artisan('sermons:re-extract', ['processing_id' => $log->processing_id, '--dry-run' => true])
            ->expectsOutputToContain('Recorded: 500.0s - 600.0s + 630.0s - 2100.0s')
            ->expectsOutputToContain('Planned:  500.0s - 600.0s + 630.0s - 2100.0s')
            ->assertExitCode(0);

        Bus::assertNothingDispatched();
    }

    /**
     * @param  list<array{id: int, section_type: string, start_time: float, end_time: float}>  $losing
     * @return array<string, mixed>
     */
    private function preview(bool $passes = true, array $losing = []): array
    {
        return [
            'structure' => ['sections' => [['type' => 'sermon', 'start_time' => 630.0, 'end_time' => 2100.0]]],
            'passes' => $passes,
            'failure_codes' => $passes ? [] : ['sermon_missing'],
            'losing_media' => $losing,
        ];
    }

    /**
     * A finished run has usually had its source deleted by CleanupTemporaryFiles,
     * so the command must say so plainly rather than dispatch a chain that will
     * fail deep inside ffmpeg.
     */
    #[Test]
    public function it_refuses_when_the_source_media_has_been_cleaned_up(): void
    {
        Bus::fake();

        $log = $this->completedRunWithTrailingPrayer(withSource: false);

        $this->artisan('sermons:re-extract', ['processing_id' => $log->processing_id])
            ->expectsOutputToContain('source media for this run is gone')
            ->assertExitCode(1);

        Bus::assertNothingDispatched();
    }

    #[Test]
    public function it_refuses_a_run_that_has_no_service_sections(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create();

        $this->artisan('sermons:re-extract', ['processing_id' => $log->processing_id])
            ->expectsOutputToContain('no service sections')
            ->assertExitCode(1);
    }

    #[Test]
    public function it_reports_an_unknown_processing_id(): void
    {
        $this->artisan('sermons:re-extract', ['processing_id' => 'does-not-exist'])
            ->expectsOutputToContain('No processing run found')
            ->assertExitCode(1);
    }

    #[Test]
    public function it_dispatches_the_chain_from_the_extraction_phase_when_confirmed(): void
    {
        Bus::fake();

        $log = $this->completedRunWithTrailingPrayer();

        $this->artisan('sermons:re-extract', ['processing_id' => $log->processing_id])
            ->expectsConfirmation('Re-cut and republish this sermon?', 'yes')
            ->expectsOutputToContain('Re-extraction dispatched')
            ->assertExitCode(0);

        // Edge evidence precedes extraction; full-service transcription is retained.
        Bus::assertDispatched(TranscribeOutputEdges::class, function (TranscribeOutputEdges $job): bool {
            return $job->chained !== [];
        });
        Bus::assertNotDispatched(DetectServiceStructure::class);
        Bus::assertNotDispatched(TranscribeFullService::class);
    }

    #[Test]
    public function it_reextracts_from_a_source_retained_for_a_review_obligation_without_restaging(): void
    {
        Bus::fake();

        $log = $this->completedRunWithTrailingPrayer();
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk,
            'section_order' => 1,
            'start_time' => 100.0,
            'end_time' => 140.0,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval,
        ]);

        $this->handleJob(new CleanupTemporaryFiles($log), app(VideoStorageService::class));

        Storage::disk('local')->assertExists((string) $log->source_file_path);

        $this->artisan('sermons:re-extract', ['processing_id' => $log->processing_id, '--yes' => true])
            ->expectsOutputToContain('Re-extraction dispatched')
            ->assertExitCode(0);

        Bus::assertDispatched(TranscribeOutputEdges::class);
    }

    /**
     * 1209, 2026-09-17: the dry run printed the recorded bounds and success, then the
     * job refused, because a held sermon sends the plan to the RMS baseline. A plan
     * that did not come from the structure is not the re-cut this command promises.
     */
    #[Test]
    public function it_refuses_a_plan_that_falls_back_to_the_recorded_bounds(): void
    {
        Bus::fake();

        [$log, $sermon] = $this->completedRunWithHeldSermon();

        $this->artisan('sermons:re-extract', ['processing_id' => $log->processing_id, '--dry-run' => true])
            ->expectsOutputToContain('sermon_section_content_held')
            ->expectsOutputToContain("--held-section={$sermon->id}")
            ->assertExitCode(1);

        Bus::assertNothingDispatched();
    }

    #[Test]
    public function it_plans_from_a_named_held_sermon_on_a_dry_run_without_recording_anything(): void
    {
        Bus::fake();

        [$log, $sermon] = $this->completedRunWithHeldSermon();

        $this->artisan('sermons:re-extract', [
            'processing_id' => $log->processing_id,
            '--held-section' => $sermon->id,
            '--dry-run' => true,
        ])
            // The sermon runs on through the closing prayer, as for any sermon section.
            ->expectsOutputToContain('Planned:  2123.0s - 3745.0s + 3745.0s - 3800.0s')
            ->expectsOutputToContain("Held:     section {$sermon->id} stays held")
            ->assertExitCode(0);

        Bus::assertNothingDispatched();
        $this->assertNull($log->fresh()->authorisedHeldSermonSpan());
    }

    /**
     * The re-cut is authorised; the release is not. The section stays held.
     */
    #[Test]
    public function it_records_the_authority_and_keeps_the_hold_when_re_cutting_a_named_held_sermon(): void
    {
        Bus::fake();

        [$log, $sermon] = $this->completedRunWithHeldSermon();

        $this->artisan('sermons:re-extract', [
            'processing_id' => $log->processing_id,
            '--held-section' => $sermon->id,
            '--yes' => true,
        ])
            ->expectsOutputToContain('Re-extraction dispatched')
            ->assertExitCode(0);

        Bus::assertDispatched(TranscribeOutputEdges::class);

        $authority = $log->fresh()->authorisedHeldSermonSpan();
        $this->assertSame($sermon->id, $authority['section_id'] ?? null);

        $sermon->refresh();
        $this->assertTrue($sermon->needs_manual_review);
        $this->assertTrue(HoldSectionForContentReview::isHeld($sermon->metadata->reviewFlags ?? []));
    }

    /**
     * A media-version bump makes every run's banked edge words stale (54 held runs at v10,
     * 2026-10-16). The command plans before anything decodes them, so it must accept a sound
     * structure and let the chain decode at TranscribeOutputEdges; ExtractSermon checks the
     * finished plan.
     */
    #[Test]
    public function it_plans_a_named_held_sermon_whose_edge_words_are_not_yet_decoded(): void
    {
        Bus::fake();
        $this->edgeWordsNotYetDecoded();

        [$log, $sermon] = $this->completedRunWithHeldSermon();

        $this->artisan('sermons:re-extract', [
            'processing_id' => $log->processing_id,
            '--held-section' => $sermon->id,
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('Planned:  2123.0s - 3745.0s + 3745.0s - 3800.0s')
            ->expectsOutputToContain('edge words are decoded at TranscribeOutputEdges')
            ->expectsOutputToContain("Held:     section {$sermon->id} stays held")
            ->assertExitCode(0);

        Bus::assertNothingDispatched();
        $this->assertNull($log->fresh()->authorisedHeldSermonSpan());
    }

    #[Test]
    public function it_dispatches_a_named_held_sermon_whose_edge_words_are_not_yet_decoded(): void
    {
        Bus::fake();
        $this->edgeWordsNotYetDecoded();

        [$log, $sermon] = $this->completedRunWithHeldSermon();

        $this->artisan('sermons:re-extract', [
            'processing_id' => $log->processing_id,
            '--held-section' => $sermon->id,
            '--yes' => true,
        ])
            ->expectsOutputToContain('Re-extraction dispatched')
            ->assertExitCode(0);

        Bus::assertDispatched(TranscribeOutputEdges::class);
        $this->assertSame($sermon->id, $log->fresh()->authorisedHeldSermonSpan()['section_id'] ?? null);
        $this->assertTrue(HoldSectionForContentReview::isHeld($sermon->fresh()->metadata->reviewFlags ?? []));
    }

    #[Test]
    public function it_dispatches_an_unheld_run_whose_edge_words_are_not_yet_decoded(): void
    {
        Bus::fake();
        $this->edgeWordsNotYetDecoded();

        $log = $this->completedRunWithTrailingPrayer();

        $this->artisan('sermons:re-extract', ['processing_id' => $log->processing_id, '--yes' => true])
            ->expectsOutputToContain('Planned:  630.0s - 2110.0s + 2110.0s - 2260.0s')
            ->assertExitCode(0);

        Bus::assertDispatched(TranscribeOutputEdges::class);
    }

    /**
     * Undecoded edge words never excuse the structure: an unnamed held sermon still refuses.
     */
    #[Test]
    public function it_refuses_an_unnamed_held_sermon_whose_edge_words_are_not_yet_decoded(): void
    {
        Bus::fake();
        $this->edgeWordsNotYetDecoded();

        [$log, $sermon] = $this->completedRunWithHeldSermon();

        $this->artisan('sermons:re-extract', ['processing_id' => $log->processing_id, '--yes' => true])
            ->expectsOutputToContain('sermon_section_content_held')
            ->expectsOutputToContain("--held-section={$sermon->id}")
            ->assertExitCode(1);

        Bus::assertNothingDispatched();
        $this->assertNull($log->fresh()->authorisedHeldSermonSpan());
    }

    #[Test]
    public function it_refuses_a_named_section_that_is_not_a_content_held_sermon_of_the_run(): void
    {
        Bus::fake();

        [$log] = $this->completedRunWithHeldSermon();
        $prayer = ServiceSection::query()
            ->where('media_processing_log_id', $log->id)
            ->where('section_type', ServiceSectionType::Prayer->value)
            ->sole();
        $otherRunsSermon = ServiceSection::factory()->create([
            'media_processing_log_id' => MediaProcessingLog::factory()->livestream()->completed()->create()->id,
            'section_type' => ServiceSectionType::Sermon->value,
        ]);

        foreach ([$prayer->id, $otherRunsSermon->id, 999999] as $sectionId) {
            $this->artisan('sermons:re-extract', [
                'processing_id' => $log->processing_id,
                '--held-section' => $sectionId,
                '--yes' => true,
            ])
                ->expectsOutputToContain('--held-section must name a content-held sermon section of this run')
                ->assertExitCode(1);
        }

        Bus::assertNothingDispatched();
        $this->assertNull($log->fresh()->authorisedHeldSermonSpan());
    }

    /**
     * A span a reviewer confirmed is a human decision, not a fallback; only the
     * recorded-bounds baseline is refused.
     */
    #[Test]
    public function it_re_cuts_identified_sections_instead_of_a_legacy_confirmed_rms_segment(): void
    {
        Bus::fake();

        $log = $this->completedRunWithTrailingPrayer();
        $segment = LivestreamSegment::factory()->speech()->create([
            'media_processing_log_id' => $log->id,
            'start_time' => 640.0,
            'end_time' => 2050.0,
        ]);
        $log->update(['processing_metadata' => ['manual_review' => ['confirmed_segment_id' => $segment->id]]]);

        $this->artisan('sermons:re-extract', ['processing_id' => $log->processing_id, '--dry-run' => true])
            ->expectsOutputToContain('Planned:  630.0s - 2110.0s + 2110.0s - 2260.0s')
            ->assertExitCode(0);

        Bus::assertNothingDispatched();
    }

    private function edgeWordsNotYetDecoded(): void
    {
        $this->mock(CueSafeExtractionPlan::class)
            ->shouldReceive('forSpans')
            ->andThrow(new OutputEdgeTimingsMissing('edge_word_timings_missing: run x window 1.000000–2.000000 model large-v3-turbo'));
    }

    /**
     * @return array{MediaProcessingLog, ServiceSection}
     */
    private function completedRunWithHeldSermon(): array
    {
        $sourcePath = 'livestream/temp/held.webm';
        Storage::disk('local')->put($sourcePath, 'video-bytes');

        $log = MediaProcessingLog::factory()->livestream()->completed()->create([
            'source_file_path' => $sourcePath,
            'sermon_start_time' => 1758.9,
            'sermon_end_time' => 3740.0,
        ]);

        $sermon = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'section_order' => 1,
            'start_time' => 2123.0,
            'end_time' => 3740.0,
            'duration' => 1617.0,
            'needs_manual_review' => true,
            'metadata' => [
                'confidence_level' => 'high',
                'review_flags' => [HoldSectionForContentReview::FLAG],
                HoldSectionForContentReview::METADATA_KEY => [[
                    'reason' => 'Sermon MP3 loses the closing words',
                    'evidence' => 'duration census',
                    'held_at' => '2026-09-13T20:23:31+00:00',
                ]],
            ],
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Prayer->value,
            'section_order' => 2,
            'start_time' => 3745.0,
            'end_time' => 3800.0,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        return [$log, $sermon];
    }

    private function completedRunWithTrailingPrayer(bool $withSource = true): MediaProcessingLog
    {
        $sourcePath = 'livestream/temp/source.mkv';

        if ($withSource) {
            Storage::disk('local')->put($sourcePath, 'video-bytes');
        }

        $log = MediaProcessingLog::factory()->livestream()->completed()->create([
            'source_file_path' => $sourcePath,
            'sermon_start_time' => 630.0,
            'sermon_end_time' => 2100.0,
        ]);

        foreach ([
            [ServiceSectionType::Sermon, 2, 630.0, 2100.0],
            [ServiceSectionType::Prayer, 3, 2110.0, 2260.0],
        ] as [$type, $order, $start, $end]) {
            ServiceSection::factory()->create([
                'media_processing_log_id' => $log->id,
                'section_type' => $type->value,
                'section_order' => $order,
                'start_time' => $start,
                'end_time' => $end,
                'needs_manual_review' => false,
                'metadata' => ['confidence_level' => 'high'],
            ]);
        }

        return $log;
    }
}
