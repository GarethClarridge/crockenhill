<?php

declare(strict_types=1);

namespace Tests\Integration\Jobs;

use App\Actions\FlagPublishedReferenceContradictsSermon;
use App\Actions\HoldSermonsSharingAudio;
use App\Contracts\SermonAnalysisInterface;
use App\Data\SermonAnalysis;
use App\Enums\ProcessingIntent;
use App\Enums\ProcessingStatus;
use App\Enums\SermonTitleProvenance;
use App\Enums\ServiceSectionType;
use App\Jobs\ProcessTranscriptWithAI;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Services\Public\SermonRepository;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use OpenAI\Exceptions\RateLimitException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\TestCase;

class ProcessTranscriptWithAITest extends TestCase
{
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    private string $sampleTranscript = 'Today we look at John chapter 10, where Jesus describes himself as the Good Shepherd. This is a rich passage full of meaning for believers. Jesus says he knows his sheep and his sheep know him, and he lays down his life for the sheep. The shepherd imagery would have been very familiar to Jesus\'s audience in first century Palestine.';

    private function createAnalysis(string $title = 'The Good Shepherd'): SermonAnalysis
    {
        return SermonAnalysis::create(
            title: $title,
            series: 'Gospel of John',
            reference: 'John 10:1-18',
            points: ['Jesus is the Good Shepherd', 'He knows His sheep'],
            summary: 'A sermon about Jesus as the Good Shepherd.',
            transcript: $this->sampleTranscript
        );
    }

    #[Test]
    #[TestWith([null, false])]
    #[TestWith(['2 John 1:10-11', false])]
    #[TestWith([null, true])]
    public function analysis_preserves_a_deliberately_cleared_hand_ruled_reference(?string $reference, bool $fallback): void
    {
        Storage::fake();
        Storage::put('transcripts/manual-reference.txt', $this->sampleTranscript);
        $sermon = Sermon::factory()->create(['reference' => $reference, 'reference_provenance' => 'curated']);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id, 'transcript_file_path' => 'transcripts/manual-reference.txt',
        ]);
        $analysis = $this->createMock(SermonAnalysisInterface::class);
        if ($fallback) {
            $analysis->expects($this->once())->method('analyzeSermon')->willThrowException(new \Exception('Unavailable'));
        } else {
            $analysis->expects($this->once())->method('analyzeSermon')->willReturn($this->createAnalysis());
        }
        $this->handleJob(new ProcessTranscriptWithAI($log), $analysis, app(SermonRepository::class));
        $this->assertSame($reference, $sermon->fresh()->reference);
        $this->assertSame('curated', $sermon->fresh()->reference_provenance?->value);
    }

    #[Test]
    public function a_recut_of_a_sermon_that_was_already_public_keeps_its_url_summary_and_points(): void
    {
        Storage::fake();
        Storage::put('transcripts/recut.txt', $this->sampleTranscript);
        $sermon = Sermon::factory()->create([
            'title' => 'Evening Sermon - June 12, 2005', 'title_provenance' => null,
            'slug' => 'evening-sermon-june-12-2005', 'summary' => 'The summary visitors have read.',
            'points' => ['The point visitors have read'], 'created_at' => now()->subYears(3),
        ]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'processing_intent' => ProcessingIntent::WholeService,
            'sermon_id' => $sermon->id, 'transcript_file_path' => 'transcripts/recut.txt',
        ]);
        $analysis = $this->createMock(SermonAnalysisInterface::class);
        $analysis->expects($this->once())->method('analyzeSermon')->willReturn($this->createAnalysis('The Good Shepherd'));

        $this->handleJob(new ProcessTranscriptWithAI($log), $analysis, app(SermonRepository::class));

        $fresh = $sermon->fresh();
        $this->assertSame('evening-sermon-june-12-2005', $fresh->slug);
        $this->assertSame('The summary visitors have read.', $fresh->summary);
        $this->assertSame(['The point visitors have read'], $fresh->points);
    }

    #[Test]
    public function a_recut_fills_analysis_the_sermon_never_had(): void
    {
        Storage::fake();
        Storage::put('transcripts/recut-empty.txt', $this->sampleTranscript);
        $sermon = Sermon::factory()->create(['summary' => null, 'points' => null, 'created_at' => now()->subYears(3)]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id, 'transcript_file_path' => 'transcripts/recut-empty.txt',
        ]);
        $analysis = $this->createMock(SermonAnalysisInterface::class);
        $analysis->expects($this->once())->method('analyzeSermon')->willReturn($this->createAnalysis());

        $this->handleJob(new ProcessTranscriptWithAI($log), $analysis, app(SermonRepository::class));

        $this->assertSame('A sermon about Jesus as the Good Shepherd.', $sermon->fresh()->summary);
        $this->assertSame(['Jesus is the Good Shepherd', 'He knows His sheep'], $sermon->fresh()->points);
    }

    /** A service cut again can leave its sermon saying exactly what it said before. */
    #[Test]
    public function a_recut_that_leaves_the_words_alone_keeps_the_analysis_and_pays_for_nothing(): void
    {
        Storage::fake();
        Storage::put('transcripts/same-words.txt', $this->sampleTranscript."\n");
        [$sermon, $log] = $this->analysedSermon('transcripts/same-words.txt');
        $sermon->update(['summary' => 'The summary the sermon has.', 'points' => ['The point it has']]);
        $service = $this->createMock(SermonAnalysisInterface::class);
        $service->expects($this->never())->method('analyzeSermon');

        $this->handleJob(new ProcessTranscriptWithAI($log), $service, app(SermonRepository::class));

        $this->assertSame('The summary the sermon has.', $sermon->fresh()->summary);
        $this->assertSame(['The point it has'], $sermon->fresh()->points);
        $this->assertSame('ai_analysis_completed', $log->fresh()->current_step);
        $this->assertSame(
            MediaProcessingLog::hashTranscriptContent($this->sampleTranscript),
            data_get($log->fresh()->processing_metadata?->toArray(), 'analysed_transcript.hash'),
        );
    }

    #[Test]
    public function a_recut_that_leaves_the_words_alone_fills_what_the_sermon_lacks_from_the_banked_analysis(): void
    {
        Storage::fake();
        Storage::put('transcripts/same-words.txt', $this->sampleTranscript);
        [$sermon, $log] = $this->analysedSermon('transcripts/same-words.txt');
        $sermon->update(['summary' => null, 'points' => null]);
        $service = $this->createMock(SermonAnalysisInterface::class);
        $service->expects($this->never())->method('analyzeSermon');

        $this->handleJob(new ProcessTranscriptWithAI($log), $service, app(SermonRepository::class));

        $this->assertSame('A sermon about Jesus as the Good Shepherd.', $sermon->fresh()->summary);
        $this->assertSame(['Jesus is the Good Shepherd', 'He knows His sheep'], $sermon->fresh()->points);
    }

    #[Test]
    public function a_recut_that_changes_the_words_is_analysed_again(): void
    {
        Storage::fake();
        Storage::put('transcripts/new-words.txt', 'Good morning. '.$this->sampleTranscript);
        [$sermon, $log] = $this->analysedSermon('transcripts/new-words.txt');
        $sermon->update(['summary' => 'The summary of the old cut.']);
        $service = $this->createMock(SermonAnalysisInterface::class);
        $service->expects($this->once())->method('analyzeSermon')->willReturn($this->createAnalysis());

        $this->handleJob(new ProcessTranscriptWithAI($log), $service, app(SermonRepository::class));

        $this->assertSame('A sermon about Jesus as the Good Shepherd.', $sermon->fresh()->summary);
    }

    /** A fallback banks the transcript with no real analysis of it, so matching words prove nothing. */
    #[Test]
    public function a_degraded_analysis_of_the_same_words_is_never_reused(): void
    {
        Storage::fake();
        Storage::put('transcripts/same-words.txt', $this->sampleTranscript);
        [, $log] = $this->analysedSermon('transcripts/same-words.txt');
        $log->update(['is_degraded_completion' => true]);
        $service = $this->createMock(SermonAnalysisInterface::class);
        $service->expects($this->once())->method('analyzeSermon')->willReturn($this->createAnalysis());

        $this->handleJob(new ProcessTranscriptWithAI($log), $service, app(SermonRepository::class));

        $this->assertFalse($log->fresh()->is_degraded_completion);
    }

    /**
     * Mid-run, the sermon's own disk still holds the cut being replaced. Sermon 1525 was analysed
     * from it on 2026-12-30: the summary described the old cut, not the one just made.
     */
    #[Test]
    public function a_recut_is_analysed_from_the_transcript_it_wrote_not_the_one_it_replaces(): void
    {
        Storage::fake('local');
        Storage::fake('historic_quarantine');
        config(['media-processing.storage.transcript_disk' => 'local']);
        $newWords = 'The words of the new cut. '.$this->sampleTranscript;
        Storage::disk('historic_quarantine')->put('transcripts/sermon_1525.md', $this->sampleTranscript);
        Storage::disk('local')->put('transcripts/sermon_1525.md', $newWords);
        [$sermon, $log] = $this->analysedSermon('transcripts/sermon_1525.md');
        $sermon->update(['asset_disk' => 'historic_quarantine']);
        $log->recordTranscriptContent(MediaProcessingLog::hashTranscriptContent($newWords));
        $service = $this->createMock(SermonAnalysisInterface::class);
        $service->expects($this->once())->method('analyzeSermon')
            ->with($newWords, $this->anything(), $this->anything())
            ->willReturn($this->createAnalysis());

        $this->handleJob(new ProcessTranscriptWithAI($log), $service, app(SermonRepository::class));

        $this->assertFalse($log->fresh()->analysisIsOwed());
    }

    /** @return array{0: Sermon, 1: MediaProcessingLog} A run's own sermon, already analysed from the sample transcript. */
    private function analysedSermon(string $transcriptPath): array
    {
        $sermon = Sermon::factory()->create(['title' => 'The Good Shepherd', 'title_provenance' => SermonTitleProvenance::AiAnalysis]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id, 'transcript_file_path' => $transcriptPath,
            'ai_analysis' => $this->createAnalysis(), 'is_degraded_completion' => false,
        ]);

        return [$sermon, $log];
    }

    #[Test]
    public function it_has_correct_retry_configuration(): void
    {
        $log = MediaProcessingLog::factory()->audio()->pending()->make();
        $job = new ProcessTranscriptWithAI($log);

        $this->assertEquals(3, $job->tries);
        $this->assertEquals(600, $job->timeout);
        $this->assertEquals([120, 300, 600], $job->backoff());
    }

    #[Test]
    public function it_processes_transcript_and_updates_sermon(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create([
            'title' => 'Untitled Sermon',
            'reference' => null,
        ]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
        ]);

        $analysis = $this->createAnalysis('The Good Shepherd');

        $mockService = $this->createMock(SermonAnalysisInterface::class);
        $mockService->expects($this->once())
            ->method('analyzeSermon')
            ->willReturn($analysis);

        Log::shouldReceive('info')->atLeast()->once();

        $job = new ProcessTranscriptWithAI($log);
        $this->handleJob($job, $mockService, $this->app->make(SermonRepository::class));

        $sermon->refresh();
        $this->assertEquals('The Good Shepherd', $sermon->title);
        $this->assertSame(SermonTitleProvenance::AiAnalysis, $sermon->title_provenance);
        $this->assertEquals('John 10:1-18', $sermon->reference);
        $this->assertEquals('A sermon about Jesus as the Good Shepherd.', $sermon->summary);

        $log->refresh();
        $this->assertNotNull($log->ai_analysis);
        $this->assertFalse($log->is_degraded_completion);
        $this->assertSame(1, $log->attempt_count);
    }

    /**
     * 899's shape: analysis took the carol reading before the sermon as its reference while
     * the sermon itself was heard announcing another text.
     */
    #[Test]
    public function it_holds_the_sermon_when_the_analysed_reference_contradicts_the_heard_one(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create(['title' => 'Untitled Sermon', 'reference' => null]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
        ]);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'church_service_item_id' => null,
            'section_type' => ServiceSectionType::Sermon,
            'start_time' => 600,
            'end_time' => 2400,
            'duration' => 1800,
            'needs_manual_review' => false,
            'metadata' => ['sermon_reference' => 'Psalm 23', 'review_flags' => []],
        ]);

        $mockService = $this->createStub(SermonAnalysisInterface::class);
        $mockService->method('analyzeSermon')->willReturn($this->createAnalysis());

        $this->handleJob(new ProcessTranscriptWithAI($log), $mockService, $this->app->make(SermonRepository::class));

        $section->refresh();
        $this->assertContains(FlagPublishedReferenceContradictsSermon::FLAG, $section->metadata?->toArray()['review_flags'] ?? []);
        $this->assertTrue($section->needs_manual_review);
    }

    /**
     * 194's shape (W19, check 2): filed as another passage than the one the analysis heard, with the
     * filed passage never named. The analysis is never shown the filed reference.
     */
    #[Test]
    public function it_holds_a_sermon_filed_under_a_passage_the_audio_does_not_preach(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create(['reference' => 'Ephesians 4:7-16', 'reference_provenance' => null, 'needs_preacher_review' => false, 'recording_metadata' => null]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
        ]);

        $mockService = $this->createStub(SermonAnalysisInterface::class);
        $mockService->method('analyzeSermon')->willReturn($this->createAnalysis());

        $this->handleJob(new ProcessTranscriptWithAI($log), $mockService, $this->app->make(SermonRepository::class));

        $sermon->refresh();
        $this->assertSame('Ephesians 4:7-16', $sermon->reference, 'The filed passage is not replaced.');
        $this->assertTrue($sermon->needs_preacher_review);
        $this->assertSame('John 10:1-18', $sermon->recording_metadata['suspect_recording']['checks']['filed_passage_not_heard']['heard']);
    }

    /**
     * A check that cannot be made never fails the run.
     */
    #[Test]
    public function a_failing_recording_check_does_not_fail_the_analysis(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);
        $check = $this->createMock(HoldSermonsSharingAudio::class);
        $check->expects($this->once())->method('__invoke')->willThrowException(new \RuntimeException('catalogue unreadable'));
        $this->instance(HoldSermonsSharingAudio::class, $check);

        $sermon = Sermon::factory()->create(['title' => 'Untitled Sermon', 'reference' => null]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
        ]);

        $mockService = $this->createStub(SermonAnalysisInterface::class);
        $mockService->method('analyzeSermon')->willReturn($this->createAnalysis());

        $this->handleJob(new ProcessTranscriptWithAI($log), $mockService, $this->app->make(SermonRepository::class));

        $this->assertFalse($log->fresh()->is_degraded_completion);
        $this->assertSame('The Good Shepherd', $sermon->fresh()->title);
    }

    /**
     * The clearing of `is_degraded_completion` above says the job succeeded. It
     * does not say what the job read, and those came apart the moment a repair
     * rewrote a transcript underneath a completed run: the flag stayed clear and
     * the queue stayed empty while the banked analysis described text that no
     * longer existed. Recording the consumed transcript is what makes freshness
     * answerable from the row rather than inferred from an empty queue.
     */
    #[Test]
    public function it_records_the_transcript_the_analysis_consumed(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create(['title' => 'Untitled Sermon', 'reference' => null]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
        ]);
        $log->recordTranscriptContent(MediaProcessingLog::hashTranscriptContent($this->sampleTranscript));

        self::assertTrue($log->fresh()->analysisIsOwed(), 'A recorded transcript with no analysis behind it owes one.');

        $mockService = $this->createStub(SermonAnalysisInterface::class);
        $mockService->method('analyzeSermon')->willReturn($this->createAnalysis());

        Log::shouldReceive('info')->atLeast()->once();

        $this->handleJob(new ProcessTranscriptWithAI($log), $mockService, $this->app->make(SermonRepository::class));

        $fresh = $log->fresh();

        self::assertSame(
            MediaProcessingLog::hashTranscriptContent($this->sampleTranscript),
            data_get($fresh->processing_metadata?->toArray() ?? [], 'analysed_transcript.hash'),
        );
        self::assertFalse($fresh->analysisIsOwed(), 'Analysis that consumed the current transcript is no longer owed.');
    }

    #[Test]
    public function it_clears_a_previous_degraded_completion_flag_on_a_genuine_success(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create(['title' => 'Untitled Sermon', 'reference' => null]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
            'is_degraded_completion' => true,
        ]);

        $mockService = $this->createStub(SermonAnalysisInterface::class);
        $mockService->method('analyzeSermon')->willReturn($this->createAnalysis());

        Log::shouldReceive('info')->atLeast()->once();

        $this->handleJob(new ProcessTranscriptWithAI($log), $mockService, $this->app->make(SermonRepository::class));

        $this->assertFalse($log->fresh()->is_degraded_completion, 'A genuine re-analysis must clear a prior degraded disposition.');
    }

    /**
     * A historic sermon's transcript is a promoted asset: once its run
     * completes and its staging batch is cleaned up, the transcript survives
     * only on the sermon's own `asset_disk`. This is the exact shape that
     * left the six 2026-09-02 degraded completions unrepairable until fixed.
     */
    #[Test]
    public function it_reads_a_transcript_from_the_sermons_asset_disk_once_staging_no_longer_has_it(): void
    {
        Storage::fake('local');
        Storage::fake('historic_quarantine');
        // Deliberately absent from every generic candidate disk.

        Storage::disk('historic_quarantine')->put('transcripts/sermon_907.md', $this->sampleTranscript);

        $sermon = Sermon::factory()->create([
            'title' => 'Sunday Backup',
            'reference' => null,
            'asset_disk' => 'historic_quarantine',
        ]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/sermon_907.md',
            'is_degraded_completion' => true,
        ]);

        $analysis = $this->createAnalysis();
        $mockService = $this->createMock(SermonAnalysisInterface::class);
        $mockService->expects($this->once())
            ->method('analyzeSermon')
            ->with($this->sampleTranscript, $this->anything(), $this->anything())
            ->willReturn($analysis);

        Log::shouldReceive('info')->atLeast()->once();

        $this->handleJob(new ProcessTranscriptWithAI($log), $mockService, $this->app->make(SermonRepository::class));

        $log->refresh();
        $sermon->refresh();
        $this->assertNotNull($log->ai_analysis);
        $this->assertFalse($log->is_degraded_completion);
        $this->assertEquals('John 10:1-18', $sermon->reference);
    }

    /**
     * The pilot's real shape: a filename title carrying the backup suffix the
     * archive stamps on a recovered upload, with a good analysis title waiting.
     * All fifteen sermons kept the filename because the placeholder rules did
     * not know this shape.
     */
    #[Test]
    public function it_replaces_a_backup_suffixed_filename_title(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create([
            'title' => 'Sunday 22Nd October 2023 [Youtube Backup]',
            'slug' => 'sunday-22nd-october-2023-youtube-backup',
        ]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
        ]);

        $mockService = $this->createStub(SermonAnalysisInterface::class);
        $mockService->method('analyzeSermon')->willReturn($this->createAnalysis('Jesus is enough'));

        Log::shouldReceive('info')->atLeast()->once();

        $this->handleJob(
            new ProcessTranscriptWithAI($log),
            $mockService,
            $this->app->make(SermonRepository::class),
        );

        $sermon->refresh();
        $this->assertSame('Jesus is enough', $sermon->title);
        $this->assertSame('jesus-is-enough', $sermon->slug);
        $this->assertSame(SermonTitleProvenance::AiAnalysis, $sermon->title_provenance);
    }

    #[Test]
    public function it_replaces_known_generated_canary_filename_titles(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $cases = [
            [
                'title' => 'Sunday 23 January 2022 101',
                'slug' => 'sunday-23-january-2022-101',
                'analysis_title' => 'Praying for our daily needs',
            ],
            [
                'title' => 'Carols By Candlelight 19 December 2021',
                'slug' => 'carols-by-candlelight-19-december-2021',
                'analysis_title' => 'God’s indescribable gift',
            ],
        ];

        $sermons = [];
        $logs = [];

        foreach ($cases as $case) {
            $sermon = Sermon::factory()->create([
                'title' => $case['title'],
                'slug' => $case['slug'],
                'title_provenance' => SermonTitleProvenance::Generated,
            ]);
            $sermons[] = $sermon;
            $logs[] = MediaProcessingLog::factory()->audio()->processing()->create([
                'sermon_id' => $sermon->id,
                'transcript_file_path' => 'transcripts/1/transcript.txt',
            ]);
        }

        $analysisService = $this->createMock(SermonAnalysisInterface::class);
        $analysisService->expects($this->exactly(2))
            ->method('analyzeSermon')
            ->willReturnOnConsecutiveCalls(
                $this->createAnalysis($cases[0]['analysis_title']),
                $this->createAnalysis($cases[1]['analysis_title']),
            );

        Log::shouldReceive('info')->atLeast()->once();

        foreach ($logs as $log) {
            $this->handleJob(
                new ProcessTranscriptWithAI($log),
                $analysisService,
                $this->app->make(SermonRepository::class),
            );
        }

        foreach ($cases as $index => $case) {
            $sermons[$index]->refresh();

            $this->assertSame($case['analysis_title'], $sermons[$index]->title);
            $this->assertSame(SermonTitleProvenance::AiAnalysis, $sermons[$index]->title_provenance);
        }
    }

    #[Test]
    public function it_does_not_replace_a_curated_date_title_that_matches_the_legacy_recogniser(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create([
            'title' => 'Sunday 3Rd May 2026',
            'slug' => 'sunday-3rd-may-2026',
            'title_provenance' => SermonTitleProvenance::Curated,
        ]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
        ]);

        $analysisService = $this->createMock(SermonAnalysisInterface::class);
        $analysisService->expects($this->once())
            ->method('analyzeSermon')
            ->willReturn($this->createAnalysis('A Proper Sermon Title'));

        Log::shouldReceive('info')->atLeast()->once();

        $this->handleJob(
            new ProcessTranscriptWithAI($log),
            $analysisService,
            $this->app->make(SermonRepository::class),
        );

        $sermon->refresh();
        $this->assertSame('Sunday 3Rd May 2026', $sermon->title);
        $this->assertSame('sunday-3rd-may-2026', $sermon->slug);
        $this->assertSame(SermonTitleProvenance::Curated, $sermon->title_provenance);
    }

    #[Test]
    public function it_leaves_a_curated_title_and_slug_alone(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create([
            'title' => 'The shepherd who lays down his life',
            'slug' => 'shepherd-lays-down-his-life',
        ]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
        ]);

        $mockService = $this->createStub(SermonAnalysisInterface::class);
        $mockService->method('analyzeSermon')->willReturn($this->createAnalysis('The Good Shepherd'));

        Log::shouldReceive('info')->atLeast()->once();

        $this->handleJob(
            new ProcessTranscriptWithAI($log),
            $mockService,
            $this->app->make(SermonRepository::class),
        );

        $sermon->refresh();
        $this->assertSame('The shepherd who lays down his life', $sermon->title);
        $this->assertSame('shepherd-lays-down-his-life', $sermon->slug);
    }

    /**
     * A historic run's series is a guess against a list the model cannot check.
     * One naming a Bible book can be checked against the sermon's own reference;
     * one that cannot is held back rather than written.
     */
    #[Test]
    public function it_applies_a_historic_series_its_reference_corroborates(): void
    {
        $log = $this->historicRun($sermon);

        $mockService = $this->createStub(SermonAnalysisInterface::class);
        $mockService->method('analyzeSermon')->willReturn(SermonAnalysis::create(
            title: 'Why we sing: Christ has defeated death',
            series: 'The Book of Exodus',
            reference: 'Exodus 15:1-21',
            points: ['One'],
            summary: 'A summary.',
            transcript: $this->sampleTranscript,
        ));

        Log::shouldReceive('info')->atLeast()->once();

        $this->handleJob(
            new ProcessTranscriptWithAI($log),
            $mockService,
            $this->app->make(SermonRepository::class),
        );

        $sermon->refresh();
        $this->assertSame('The Book of Exodus', $sermon->series);
        $this->assertArrayNotHasKey(
            'sermon_series_suggestion',
            $log->refresh()->processing_metadata?->toArray() ?? [],
        );
    }

    #[Test]
    public function it_holds_back_a_historic_series_nothing_corroborates(): void
    {
        $log = $this->historicRun($sermon);

        $mockService = $this->createStub(SermonAnalysisInterface::class);
        $mockService->method('analyzeSermon')->willReturn(SermonAnalysis::create(
            title: 'God provides a Lamb',
            series: 'Easter: Good Friday',
            reference: 'John 19:15-30',
            points: ['One'],
            summary: 'A summary.',
            transcript: $this->sampleTranscript,
        ));

        Log::shouldReceive('info')->atLeast()->once();

        $this->handleJob(
            new ProcessTranscriptWithAI($log),
            $mockService,
            $this->app->make(SermonRepository::class),
        );

        $sermon->refresh();
        $this->assertNull($sermon->series);

        $suggestion = $log->refresh()->processing_metadata?->toArray()['sermon_series_suggestion'] ?? null;

        $this->assertSame('Easter: Good Friday', $suggestion['series']);
        $this->assertSame('not_corroborated_by_reference', $suggestion['reason']);
    }

    /**
     * A weekly run holds an uncorroborated series too. The model is given the
     * same undated list of every series on either path, so a weekly run has no
     * more context for the current series than a historic one (2026-10-14).
     */
    #[Test]
    public function it_holds_an_uncorroborated_series_on_a_weekly_run_too(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create(['series' => null, 'reference' => null]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
        ]);

        $mockService = $this->createStub(SermonAnalysisInterface::class);
        $mockService->method('analyzeSermon')->willReturn(SermonAnalysis::create(
            title: 'God provides a Lamb',
            series: 'Easter: Good Friday',
            reference: 'John 19:15-30',
            points: ['One'],
            summary: 'A summary.',
            transcript: $this->sampleTranscript,
        ));

        Log::shouldReceive('info')->atLeast()->once();

        $this->handleJob(
            new ProcessTranscriptWithAI($log),
            $mockService,
            $this->app->make(SermonRepository::class),
        );

        $this->assertNull($sermon->refresh()->series);
        $this->assertSame('Easter: Good Friday', $log->refresh()->processing_metadata['sermon_series_suggestion']['series'] ?? null);
    }

    private function historicRun(?Sermon &$sermon): MediaProcessingLog
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create(['series' => null, 'reference' => null]);

        return MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
            'historic_import_operation_id' => $this->createHistoricImportOperation()->id,
        ]);
    }

    #[Test]
    public function it_reslugs_a_livestream_placeholder_sermon_from_the_ai_title(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create([
            'title' => 'Evening Sermon - January 16, 2022',
            'slug' => 'evening-sermon-january-16-2022',
        ]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
        ]);

        $mockService = $this->createMock(SermonAnalysisInterface::class);
        $mockService->expects($this->once())
            ->method('analyzeSermon')
            ->willReturn($this->createAnalysis('The Good Shepherd'));

        Log::shouldReceive('info')->atLeast()->once();

        $job = new ProcessTranscriptWithAI($log);
        $this->handleJob($job, $mockService, $this->app->make(SermonRepository::class));

        $sermon->refresh();
        $this->assertEquals('The Good Shepherd', $sermon->title);
        $this->assertEquals('the-good-shepherd', $sermon->slug);
    }

    #[Test]
    public function it_suffixes_the_reslugged_sermon_when_the_ai_title_collides(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        Sermon::factory()->create([
            'title' => 'The Good Shepherd',
            'slug' => 'the-good-shepherd',
        ]);

        $sermon = Sermon::factory()->create([
            'title' => 'Morning Sermon - January 16, 2022',
            'slug' => 'morning-sermon-january-16-2022',
        ]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
        ]);

        $mockService = $this->createMock(SermonAnalysisInterface::class);
        $mockService->expects($this->once())
            ->method('analyzeSermon')
            ->willReturn($this->createAnalysis('The Good Shepherd'));

        Log::shouldReceive('info')->atLeast()->once();

        $job = new ProcessTranscriptWithAI($log);
        $this->handleJob($job, $mockService, $this->app->make(SermonRepository::class));

        $sermon->refresh();
        $this->assertEquals('the-good-shepherd-1', $sermon->slug);
    }

    #[Test]
    public function it_preserves_a_hand_curated_slug_when_applying_the_ai_title(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create([
            'title' => 'Evening Sermon - January 16, 2022',
            'slug' => 'a-slug-the-office-chose',
        ]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
        ]);

        $mockService = $this->createMock(SermonAnalysisInterface::class);
        $mockService->expects($this->once())
            ->method('analyzeSermon')
            ->willReturn($this->createAnalysis('The Good Shepherd'));

        Log::shouldReceive('info')->atLeast()->once();

        $job = new ProcessTranscriptWithAI($log);
        $this->handleJob($job, $mockService, $this->app->make(SermonRepository::class));

        $sermon->refresh();
        $this->assertEquals('The Good Shepherd', $sermon->title);
        $this->assertEquals('a-slug-the-office-chose', $sermon->slug);
    }

    #[Test]
    public function it_leaves_the_slug_alone_when_the_title_is_already_curated(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create([
            'title' => 'Draw Near By The Blood Of Jesus',
            'slug' => 'draw-near-by-the-blood-of-jesus',
        ]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
        ]);

        $mockService = $this->createMock(SermonAnalysisInterface::class);
        $mockService->expects($this->once())
            ->method('analyzeSermon')
            ->willReturn($this->createAnalysis('The Good Shepherd'));

        Log::shouldReceive('info')->atLeast()->once();

        $job = new ProcessTranscriptWithAI($log);
        $this->handleJob($job, $mockService, $this->app->make(SermonRepository::class));

        $sermon->refresh();
        $this->assertEquals('Draw Near By The Blood Of Jesus', $sermon->title);
        $this->assertEquals('draw-near-by-the-blood-of-jesus', $sermon->slug);
        $this->assertNull($sermon->title_provenance);
    }

    #[Test]
    public function it_uses_fallback_when_transcript_path_is_empty(): void
    {
        Storage::fake();

        $sermon = Sermon::factory()->create(['title' => 'Untitled']);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => null,
            'original_filename' => 'sermon-2026-01-15.mp3',
        ]);

        $mockService = $this->createMock(SermonAnalysisInterface::class);
        // analyzeSermon should NOT be called when transcript path is null
        // (it throws before getting there, then uses fallback)
        $mockService->expects($this->never())
            ->method('analyzeSermon');

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('error')->atLeast()->once();

        $job = new ProcessTranscriptWithAI($log);
        $this->handleJob($job, $mockService, $this->app->make(SermonRepository::class));

        // Falls back to a simple analysis without throwing
        $log->refresh();
        $this->assertEquals('ai_analysis_fallback', $log->current_step);
        $this->assertTrue($log->is_degraded_completion);
    }

    #[Test]
    public function it_uses_fallback_analysis_when_ai_service_fails(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create(['title' => 'Untitled']);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
            'original_filename' => 'sermon-2026-01-15.mp3',
        ]);

        $mockService = $this->createMock(SermonAnalysisInterface::class);
        $mockService->expects($this->once())
            ->method('analyzeSermon')
            ->willThrowException(new \Exception('AI service unavailable'));

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('error')->atLeast()->once();

        $job = new ProcessTranscriptWithAI($log);
        $this->handleJob($job, $mockService, $this->app->make(SermonRepository::class));

        // Should not throw - fallback was used
        $log->refresh();
        $this->assertNotNull($log->ai_analysis);
        $this->assertEquals('ai_analysis_fallback', $log->current_step);
        $this->assertTrue($log->is_degraded_completion);
    }

    /**
     * `$tries` and `backoff()` were declared but unreachable: the catch degraded on the first
     * exception and never rethrew, so the queue saw a successful job. On 2026-09-02 six runs met a
     * flex-capacity refusal, each got one 12-18 second attempt, and each banked empty analysis as a
     * completed sermon. A provider refusal must cost the attempts it was given.
     */
    #[Test]
    public function it_retries_rather_than_degrading_when_the_provider_failure_is_transient(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create(['title' => 'Untitled']);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
            'original_filename' => 'sermon-2026-01-15.mp3',
        ]);

        $mockService = $this->createMock(SermonAnalysisInterface::class);
        $mockService->expects($this->once())
            ->method('analyzeSermon')
            ->willThrowException($this->wrappedFlexRefusal());

        $job = new ProcessTranscriptWithAI($log);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('OpenAI API call failed.');

        try {
            $this->handleJob($job, $mockService, $this->app->make(SermonRepository::class));
        } finally {
            $log->refresh();
            $this->assertFalse($log->is_degraded_completion, 'A retryable failure must not bank empty analysis.');
            $this->assertNotEquals('ai_analysis_fallback', $log->current_step);
        }
    }

    /**
     * The retry budget is finite. Once it is spent the run still degrades rather than failing
     * outright, which keeps the existing end state — but only after the provider has genuinely been
     * asked three times.
     */
    #[Test]
    public function it_degrades_once_the_retry_budget_for_a_transient_failure_is_spent(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create(['title' => 'Untitled']);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
            'original_filename' => 'sermon-2026-01-15.mp3',
        ]);

        $mockService = $this->createMock(SermonAnalysisInterface::class);
        $mockService->expects($this->once())
            ->method('analyzeSermon')
            ->willThrowException($this->wrappedFlexRefusal());

        $queueJob = $this->createStub(Job::class);
        $queueJob->method('attempts')->willReturn(3);

        $job = new ProcessTranscriptWithAI($log);
        $job->setJob($queueJob);
        $this->handleJob($job, $mockService, $this->app->make(SermonRepository::class));

        $log->refresh();
        $this->assertTrue($log->is_degraded_completion);
        $this->assertEquals('ai_analysis_fallback', $log->current_step);
    }

    /**
     * A flex-capacity 429 as the analysis service actually reports it: wrapped in a generic message,
     * with the provider exception attached as the cause. Without `previous` the job cannot tell this
     * apart from a malformed response, and degrades immediately.
     */
    private function wrappedFlexRefusal(): \Exception
    {
        $refusal = new RateLimitException(new Response(429, [], json_encode([
            'error' => ['message' => 'Flex does not have sufficient resources available.', 'code' => 'flex_unavailable'],
        ], JSON_THROW_ON_ERROR)));

        return new \Exception('OpenAI API call failed.', previous: $refusal);
    }

    #[Test]
    public function the_fallback_preserves_a_curated_title_when_ai_analysis_fails(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create([
            'title' => 'Draw Near By The Blood Of Jesus',
            'slug' => 'draw-near-by-the-blood-of-jesus',
        ]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
            'original_filename' => 'sermon-2026-01-15.mp3',
        ]);

        $mockService = $this->createMock(SermonAnalysisInterface::class);
        $mockService->expects($this->once())
            ->method('analyzeSermon')
            ->willThrowException(new \Exception('AI service unavailable'));

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('error')->atLeast()->once();

        $job = new ProcessTranscriptWithAI($log);
        $this->handleJob($job, $mockService, $this->app->make(SermonRepository::class));

        $sermon->refresh();
        $this->assertEquals('Draw Near By The Blood Of Jesus', $sermon->title);
        $this->assertEquals('draw-near-by-the-blood-of-jesus', $sermon->slug);
    }

    #[Test]
    public function the_fallback_keeps_a_placeholder_title_rather_than_downgrading_to_a_junk_filename(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create([
            'title' => 'Evening Sermon - January 16, 2022',
            'slug' => 'evening-sermon-january-16-2022',
        ]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
            'original_filename' => '17-55.mkv',
        ]);

        $mockService = $this->createMock(SermonAnalysisInterface::class);
        $mockService->expects($this->once())
            ->method('analyzeSermon')
            ->willThrowException(new \Exception('AI service unavailable'));

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('error')->atLeast()->once();

        $job = new ProcessTranscriptWithAI($log);
        $this->handleJob($job, $mockService, $this->app->make(SermonRepository::class));

        $sermon->refresh();
        $this->assertEquals('Evening Sermon - January 16, 2022', $sermon->title);
        $this->assertEquals('evening-sermon-january-16-2022', $sermon->slug);
    }

    #[Test]
    public function the_fallback_still_upgrades_a_placeholder_title_from_a_usable_filename(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create([
            'title' => 'Evening Sermon - January 16, 2022',
            'slug' => 'evening-sermon-january-16-2022',
        ]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
            'original_filename' => 'The Good Shepherd.mp3',
        ]);

        $mockService = $this->createMock(SermonAnalysisInterface::class);
        $mockService->expects($this->once())
            ->method('analyzeSermon')
            ->willThrowException(new \Exception('AI service unavailable'));

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('error')->atLeast()->once();

        $job = new ProcessTranscriptWithAI($log);
        $this->handleJob($job, $mockService, $this->app->make(SermonRepository::class));

        $sermon->refresh();
        $this->assertEquals('The Good Shepherd', $sermon->title);
        $this->assertEquals('the-good-shepherd', $sermon->slug);
    }

    #[Test]
    public function the_fallback_title_keeps_ordinal_suffixes_lowercase(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create([
            'title' => 'Evening Sermon - January 16, 2022',
            'slug' => 'evening-sermon-january-16-2022',
        ]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
            'original_filename' => 'Harvest 21st September.mp3',
        ]);

        $mockService = $this->createMock(SermonAnalysisInterface::class);
        $mockService->expects($this->once())
            ->method('analyzeSermon')
            ->willThrowException(new \Exception('AI service unavailable'));

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('error')->atLeast()->once();

        $job = new ProcessTranscriptWithAI($log);
        $this->handleJob($job, $mockService, $this->app->make(SermonRepository::class));

        $sermon->refresh();
        $this->assertEquals('Harvest 21st September', $sermon->title);
        $this->assertEquals('harvest-21st-september', $sermon->slug);
    }

    #[Test]
    public function the_fallback_does_not_wipe_an_existing_summary_and_points(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create([
            'title' => 'Draw Near By The Blood Of Jesus',
            'summary' => 'A careful walk through Hebrews 10.',
            'points' => [['point' => 'The new and living way', 'sub_points' => []]],
        ]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
            'original_filename' => 'sermon-2026-01-15.mp3',
        ]);

        $mockService = $this->createMock(SermonAnalysisInterface::class);
        $mockService->expects($this->once())
            ->method('analyzeSermon')
            ->willThrowException(new \Exception('AI service unavailable'));

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('error')->atLeast()->once();

        $job = new ProcessTranscriptWithAI($log);
        $this->handleJob($job, $mockService, $this->app->make(SermonRepository::class));

        $sermon->refresh();
        $this->assertEquals('A careful walk through Hebrews 10.', $sermon->summary);
        $this->assertEquals([['point' => 'The new and living way', 'sub_points' => []]], $sermon->points);
    }

    #[Test]
    public function it_preserves_id3_title_over_ai_title_when_valid(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create(['title' => 'Untitled']);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
            'processing_metadata' => [
                'id3_metadata' => [
                    'title' => 'ID3 Sermon Title',
                    'series' => null,
                    'reference' => null,
                ],
            ],
        ]);

        $analysis = $this->createAnalysis('AI Generated Title');

        $mockService = $this->createMock(SermonAnalysisInterface::class);
        $mockService->expects($this->once())
            ->method('analyzeSermon')
            ->willReturn($analysis);

        Log::shouldReceive('info')->atLeast()->once();

        $job = new ProcessTranscriptWithAI($log);
        $this->handleJob($job, $mockService, $this->app->make(SermonRepository::class));

        $sermon->refresh();
        // ID3 title should be preserved, not overwritten by AI
        $this->assertEquals('Untitled', $sermon->title);
    }

    #[Test]
    public function it_uses_ai_title_when_id3_title_looks_like_filename(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create(['title' => 'Untitled']);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
            'processing_metadata' => [
                'id3_metadata' => [
                    'title' => 'sermon_2026-01-15.mp3', // looks like a filename
                    'series' => null,
                    'reference' => null,
                ],
            ],
        ]);

        $analysis = $this->createAnalysis('A Proper Sermon Title');

        $mockService = $this->createMock(SermonAnalysisInterface::class);
        $mockService->expects($this->once())
            ->method('analyzeSermon')
            ->willReturn($analysis);

        Log::shouldReceive('info')->atLeast()->once();

        $job = new ProcessTranscriptWithAI($log);
        $this->handleJob($job, $mockService, $this->app->make(SermonRepository::class));

        $sermon->refresh();
        $this->assertEquals('A Proper Sermon Title', $sermon->title);
        $this->assertSame(SermonTitleProvenance::AiAnalysis, $sermon->title_provenance);
    }

    #[Test]
    public function it_replaces_bare_time_titles_with_the_ai_title(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create(['title' => '18 08']);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
        ]);

        $analysis = $this->createAnalysis('A Proper Sermon Title');

        $mockService = $this->createMock(SermonAnalysisInterface::class);
        $mockService->expects($this->once())
            ->method('analyzeSermon')
            ->willReturn($analysis);

        Log::shouldReceive('info')->atLeast()->once();

        $job = new ProcessTranscriptWithAI($log);
        $this->handleJob($job, $mockService, $this->app->make(SermonRepository::class));

        $sermon->refresh();
        $this->assertEquals('A Proper Sermon Title', $sermon->title);
    }

    #[Test]
    public function it_replaces_date_only_titles_with_the_ai_title(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        // A livestream named "Sunday 3rd May 2026.mp4" title-cases into a
        // date-only placeholder — not a curated title, so the AI title wins
        // (every sermon in the 2026-07-10 test-set-2 batch kept its filename).
        $sermon = Sermon::factory()->create([
            'title' => 'Sunday 3Rd May 2026',
            'title_provenance' => null,
        ]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
        ]);

        $analysis = $this->createAnalysis('A Proper Sermon Title');

        $mockService = $this->createMock(SermonAnalysisInterface::class);
        $mockService->expects($this->once())
            ->method('analyzeSermon')
            ->willReturn($analysis);

        Log::shouldReceive('info')->atLeast()->once();

        $job = new ProcessTranscriptWithAI($log);
        $this->handleJob($job, $mockService, $this->app->make(SermonRepository::class));

        $sermon->refresh();
        $this->assertEquals('A Proper Sermon Title', $sermon->title);
        $this->assertSame(SermonTitleProvenance::AiAnalysis, $sermon->title_provenance);
    }

    #[Test]
    public function it_passes_processing_id_through_to_analysis_service(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create(['title' => 'Untitled Sermon']);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
        ]);

        $analysis = $this->createAnalysis();

        $mockService = $this->createMock(SermonAnalysisInterface::class);
        $mockService->expects($this->once())
            ->method('analyzeSermon')
            ->with(
                $this->isString(),
                $this->isArray(),
                $this->equalTo($log->processing_id),
            )
            ->willReturn($analysis);

        Log::shouldReceive('info')->atLeast()->once();

        $job = new ProcessTranscriptWithAI($log);
        $this->handleJob($job, $mockService, $this->app->make(SermonRepository::class));
    }

    #[Test]
    public function failed_method_leaves_the_run_to_the_failure_handler(): void
    {
        $log = MediaProcessingLog::factory()->audio()->processing()->create();

        Log::shouldReceive('error')->atLeast()->once();

        $job = new ProcessTranscriptWithAI($log);
        $job->failed(new \Exception('Permanent AI failure'));

        $log->refresh();
        $this->assertNotSame(ProcessingStatus::Failed, $log->status, 'The failure handler decides that, once no attempt is left.');
    }

    #[Test]
    public function it_updates_sermon_summary_and_points_regardless_of_id3(): void
    {
        Storage::fake();
        Storage::put('transcripts/1/transcript.txt', $this->sampleTranscript);

        $sermon = Sermon::factory()->create(['summary' => null, 'points' => null]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'sermon_id' => $sermon->id,
            'transcript_file_path' => 'transcripts/1/transcript.txt',
            'processing_metadata' => [
                'id3_metadata' => [
                    'title' => 'ID3 Title',
                    'series' => 'ID3 Series',
                    'reference' => 'Romans 8:28',
                ],
            ],
        ]);

        $analysis = $this->createAnalysis('AI Title');

        $mockService = $this->createMock(SermonAnalysisInterface::class);
        $mockService->expects($this->once())
            ->method('analyzeSermon')
            ->willReturn($analysis);

        Log::shouldReceive('info')->atLeast()->once();

        $job = new ProcessTranscriptWithAI($log);
        $this->handleJob($job, $mockService, $this->app->make(SermonRepository::class));

        $sermon->refresh();
        // Summary and points always updated from AI
        $this->assertEquals('A sermon about Jesus as the Good Shepherd.', $sermon->summary);
        $this->assertNotEmpty($sermon->points);
    }
}
