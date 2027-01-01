<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use FilesystemIterator;
use PhpToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The historic import only sets up and orders weekly runs, so shared code should not ask whether a
 * run is historic (G30, #1503). Two lists record where it still does, and both may only get shorter.
 *
 * "Shared" is every PHP file in `app`, `bootstrap` and `routes`, except those with "Historic" in their
 * path and those in {@see self::IMPORT_FOLDERS}. Config is left out: it holds the import's settings.
 *
 * "Historic" is any class, method, variable or key with that word in its name. Comments and sentences
 * do not count. {@see self::STILL_KNOW_ABOUT_THE_IMPORT} lists those files.
 *
 * A file listed there could gain another check unseen, so {@see self::STILL_ASK} also counts, file by
 * file, each use of a name that tells an import run from another ({@see self::QUESTIONS}). Two of
 * those names do not contain the word.
 *
 * It is a text check: a check made through a new, neutral name has to be added to QUESTIONS by hand.
 */
class HistoricImportStaysSeparateTest extends TestCase
{
    private const array SHARED_FOLDERS = ['app/', 'bootstrap/', 'routes/'];

    /** Code that may know about the import: anything with "Historic" in its path, and commands run by hand. */
    private const array IMPORT_FOLDERS = ['app/Services/Import/', 'app/Console/Commands/'];

    /** The names that tell a run of the import from another. */
    private const array QUESTIONS = [
        'historic_import_operation_id', 'historicImportOperation', 'historicImportJobKey', 'historicStagingContext',
        'isImportedFromHistoricBundle', 'suppressIfHistoric', 'historicQueueFor', 'holdingDisk', 'resultsAwaitRelease',
    ];

    /**
     * Shared files that still know about the import. This list may only get shorter.
     *
     * @var list<string>
     */
    private const array STILL_KNOW_ABOUT_THE_IMPORT = [
        'app/Actions/BackfillAudioTimeline.php',
        'app/Actions/ExtractForCorpusRerun.php',
        'app/Actions/FlagSermonRecutShortening.php',
        'app/Actions/HoldSectionForContentReview.php',
        'app/Actions/Publication/ApproveSectionForPublication.php',
        'app/Actions/Publication/ReplacePublishedTalk.php',
        'app/Actions/RecomposeForCorpusRerun.php',
        'app/Actions/RecordSermonWithoutRecording.php',
        'app/Actions/RedetectForCorpusRerun.php',
        'app/Actions/RedetectStructureOnRecoveredEvidence.php',
        'app/Actions/RetranscribeForCorpusRerun.php',
        'app/Actions/ServiceReview/ResumeAnsweredEnsembleReview.php',
        'app/Actions/ServiceReview/ResumeAnsweredSermonComposition.php',
        'app/Actions/ServiceReview/SaveServiceSection.php',
        'app/Actions/WithdrawCorpusRerunRound.php',
        'app/Data/ProcessingMetadata.php',
        'app/Data/SermonCreationOptions.php',
        'app/Enums/ProcessingStep.php',
        'app/Http/Controllers/Admin/ServiceArtifactAudioController.php',
        'app/Http/Controllers/Admin/ServiceSectionCandidateMediaController.php',
        'app/Http/Controllers/SongVideoController.php',
        'app/Jobs/AnalyzeSegments.php',
        'app/Jobs/AutoPublishServiceSection.php',
        'app/Jobs/CleanupTemporaryFiles.php',
        'app/Jobs/DetectServiceStructure.php',
        'app/Jobs/ExtractSermon.php',
        'app/Jobs/PrepareSectionPublicationCandidates.php',
        'app/Jobs/PublishWeeklySermon.php',
        'app/Jobs/RecheckUnresolvedTalkSpeakers.php',
        'app/Jobs/ReconcileServiceSections.php',
        'app/Jobs/RecordCorpusRerunTranscription.php',
        'app/Jobs/SendCompletionNotification.php',
        'app/Jobs/StoreSermonVideo.php',
        'app/Jobs/SubmitToProcessing.php',
        'app/Livewire/Admin/ChurchServices/Concerns/ReviewsServiceSections.php',
        'app/Models/MediaProcessingLog.php',
        'app/Models/Sermon.php',
        'app/Models/SermonRedirect.php',
        'app/Models/SongUsageReport.php',
        'app/Models/SongVideo.php',
        'app/Providers/AppServiceProvider.php',
        'app/Providers/ChurchServiceDomainServiceProvider.php',
        'app/Queries/ServiceReviewCohortQuery.php',
        'app/Services/ChurchService/ChurchServiceConvergenceAuditor.php',
        'app/Services/ChurchService/ChurchServiceConvergenceBundleImporter.php',
        'app/Services/ChurchService/ChurchServiceCorpusCompleteness.php',
        'app/Services/ChurchService/ChurchServiceCorpusExpectation.php',
        'app/Services/ChurchService/ChurchServiceCorpusMembership.php',
        'app/Services/ChurchService/ChurchServiceProjector.php',
        'app/Services/ChurchService/CurrentEraChurchServiceReprojection.php',
        'app/Services/ChurchService/ExtractedSectionMediaChecker.php',
        'app/Services/ChurchService/ItemGroundTruthArmComparison.php',
        'app/Services/ChurchService/OutputEdgeCheck.php',
        'app/Services/ChurchService/SectionPublication/PublishedSectionReconciler.php',
        'app/Services/ChurchService/SectionPublication/SongBoundaryEvidenceBackfill.php',
        'app/Services/ChurchService/SectionPublication/SongPublicationHandler.php',
        'app/Services/ChurchService/SectionPublication/SongPublicationReviewPolicy.php',
        'app/Services/ChurchService/SectionPublication/TalkPublicationHandler.php',
        'app/Services/ChurchService/ServiceAuditPacket.php',
        'app/Services/ChurchService/ServiceSectionSyncService.php',
        'app/Services/ChurchService/SourceAdapters/LivestreamSourceAdapter.php',
        'app/Services/ChurchService/Structure/EnsembleReviewGate.php',
        'app/Services/ChurchService/Structure/ServiceStructureEnsembleRunner.php',
        'app/Services/ChurchService/Structure/ValidationContext.php',
        'app/Services/DetectorEvaluation/BankedRunInputs.php',
        'app/Services/DetectorEvaluation/FreezeDetectorCaseBook.php',
        'app/Services/DetectorEvaluation/SoundStageFlagRecompute.php',
        'app/Services/Email/FreezeOosSemanticEvaluationCorpus.php',
        'app/Services/Email/InboundEmailImportService.php',
        'app/Services/Email/OosArchiveAssertionBundle.php',
        'app/Services/Email/OosParserArmRunner.php',
        'app/Services/Media/Audio/AudioCompressionService.php',
        'app/Services/Media/Audio/ServiceTranscriptRedecoder.php',
        'app/Services/Media/Audio/ServiceTranscriptRepetitionScreen.php',
        'app/Services/Media/Audio/SupersededTranscriptFallback.php',
        'app/Services/Media/Audio/TranscriptRedecodeReport.php',
        'app/Services/Media/ExtractedMediaDurationProbe.php',
        'app/Services/Media/MediaDiskReachability.php',
        'app/Services/Media/PacketCountedMediaDuration.php',
        'app/Services/Media/RecordedVideoOutput.php',
        'app/Services/Media/Video/VideoExtractionService.php',
        'app/Services/Media/Video/VideoStorageService.php',
        'app/Services/Monitoring/Checks/UnfinishedRecordingsCheck.php',
        'app/Services/Processing/MediaProcessingRunTransitionService.php',
        'app/Services/Processing/ProcessingNotificationRouter.php',
        'app/Services/Processing/ProcessingPhaseRegistry.php',
        'app/Services/Processing/ProcessingPipelineBuilder.php',
        'app/Services/Processing/ProcessingRunFailureHandler.php',
        'app/Services/Processing/ProcessingRunOrchestrator.php',
        'app/Services/Processing/UnifiedMediaProcessor.php',
        'app/Services/Sermon/LivestreamSegmentationService.php',
        'app/Services/Sermon/SermonCreationService.php',
        'app/Services/Sermon/SermonStorageService.php',
        'app/Services/Song/SongVideoService.php',
        'app/Support/MediaAssetPath.php',
        'app/Support/SermonTextRegenerationDebt.php',
        'bootstrap/app.php',
    ];

    /**
     * How often each shared file still asks which kind of run it has. No number may go up.
     *
     * @var array<string, int>
     */
    private const array STILL_ASK = [
        'app/Actions/BackfillAudioTimeline.php' => 1,
        'app/Actions/ExtractForCorpusRerun.php' => 1,
        'app/Actions/Publication/ApproveSectionForPublication.php' => 3,
        'app/Actions/Publication/ReplacePublishedTalk.php' => 2,
        'app/Actions/RecordSermonWithoutRecording.php' => 1,
        'app/Actions/RetranscribeForCorpusRerun.php' => 2,
        'app/Actions/ServiceReview/ResumeAnsweredEnsembleReview.php' => 1,
        'app/Actions/ServiceReview/ResumeAnsweredSermonComposition.php' => 1,
        'app/Actions/ServiceReview/SaveServiceSection.php' => 1,
        'app/Http/Controllers/Admin/ServiceArtifactAudioController.php' => 1,
        'app/Http/Controllers/Admin/ServiceSectionCandidateMediaController.php' => 1,
        'app/Jobs/AnalyzeSegments.php' => 3,
        'app/Jobs/DetectServiceStructure.php' => 2,
        'app/Jobs/ExtractSermon.php' => 1,
        'app/Jobs/PrepareSectionPublicationCandidates.php' => 9,
        'app/Jobs/PublishWeeklySermon.php' => 1,
        'app/Jobs/ReconcileServiceSections.php' => 1,
        'app/Jobs/SendCompletionNotification.php' => 1,
        'app/Jobs/StoreSermonVideo.php' => 4,
        'app/Jobs/SubmitToProcessing.php' => 3,
        'app/Livewire/Admin/ChurchServices/Concerns/ReviewsServiceSections.php' => 1,
        'app/Models/MediaProcessingLog.php' => 11,
        'app/Models/Sermon.php' => 1,
        'app/Models/SermonRedirect.php' => 1,
        'app/Models/SongUsageReport.php' => 3,
        'app/Models/SongVideo.php' => 1,
        'app/Services/ChurchService/ExtractedSectionMediaChecker.php' => 1,
        'app/Services/ChurchService/OutputEdgeCheck.php' => 1,
        'app/Services/ChurchService/SectionPublication/PublishedSectionReconciler.php' => 1,
        'app/Services/ChurchService/SectionPublication/SongBoundaryEvidenceBackfill.php' => 1,
        'app/Services/ChurchService/SectionPublication/TalkPublicationHandler.php' => 5,
        'app/Services/ChurchService/ServiceAuditPacket.php' => 1,
        'app/Services/DetectorEvaluation/BankedRunInputs.php' => 1,
        'app/Services/DetectorEvaluation/FreezeDetectorCaseBook.php' => 1,
        'app/Services/Media/Audio/ServiceTranscriptRedecoder.php' => 1,
        'app/Services/Media/Audio/TranscriptRedecodeReport.php' => 2,
        'app/Services/Monitoring/Checks/UnfinishedRecordingsCheck.php' => 1,
        'app/Services/Processing/MediaProcessingRunTransitionService.php' => 4,
        'app/Services/Processing/ProcessingNotificationRouter.php' => 4,
        'app/Services/Processing/ProcessingPhaseRegistry.php' => 1,
        'app/Services/Processing/ProcessingPipelineBuilder.php' => 1,
        'app/Services/Processing/ProcessingRunFailureHandler.php' => 3,
        'app/Services/Processing/ProcessingRunOrchestrator.php' => 13,
        'app/Services/Sermon/LivestreamSegmentationService.php' => 1,
        'app/Services/Sermon/SermonCreationService.php' => 10,
        'app/Services/Sermon/WeeklyPublicationGate.php' => 1,
        'app/Services/Song/SongVideoService.php' => 3,
        'app/Support/MediaAssetPath.php' => 1,
    ];

    #[Test]
    public function no_shared_file_asks_again_whether_a_run_is_historic(): void
    {
        $found = [];

        foreach ($this->sharedFiles() as $path => $source) {
            if (($asked = $this->timesAsked($source)) > 0) {
                $found[$path] = $asked;
            }
        }

        ksort($found);
        $more = array_filter($found, static fn (int $asked, string $path): bool => $asked > (self::STILL_ASK[$path] ?? 0), ARRAY_FILTER_USE_BOTH);
        $this->assertSame([], $more, 'These ask more often than before whether a run is historic. Give every run the same behaviour, or have the import set the value when it starts the run (#1503).');
        $this->assertSame($found, self::STILL_ASK, 'These ask less often now; lower the numbers in the list.');
    }

    #[Test]
    #[DataProvider('questions')]
    public function it_counts_each_time_code_asks(string $code, int $expected): void
    {
        $this->assertSame($expected, $this->timesAsked("<?php\n{$code}"));
    }

    /**
     * @return iterable<string, array{0: string, 1: int}>
     */
    public static function questions(): iterable
    {
        yield 'two checks of the run' => ['$a = $run->historic_import_operation_id === null; $b = $run?->historicImportJobKey();', 2];
        yield 'query' => ["\$query->whereNull('historic_import_operation_id')->where(\"runs.historic_import_operation_id\", 1);", 2];
        yield 'neutral names' => ['return MediaAssetPath::holdingDisk() === null || $run->resultsAwaitRelease();', 2];
        yield 'comment' => ['// historic_import_operation_id', 0];
        yield 'part of a longer name' => ['$withholdingDiskName = $this->withholdingDisk();', 0];
    }

    #[Test]
    public function no_other_shared_file_knows_about_the_historic_import(): void
    {
        $found = $this->sharedFilesThatKnowAboutTheImport();

        $new = array_values(array_diff($found, self::STILL_KNOW_ABOUT_THE_IMPORT));
        $this->assertSame([], $new, 'Shared code must not ask whether a run is historic. Give every run the same behaviour, or have the import set the value when it starts the run (#1503): '.implode(', ', $new));

        $gone = array_values(array_diff(self::STILL_KNOW_ABOUT_THE_IMPORT, $found));
        $this->assertSame([], $gone, 'These no longer know about the import; remove them from the list: '.implode(', ', $gone));
    }

    #[Test]
    #[DataProvider('snippets')]
    public function it_recognises_code_that_knows_about_the_import(string $code, bool $expected): void
    {
        $this->assertSame($expected, $this->knowsAboutTheImport("<?php\n{$code}"));
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function snippets(): iterable
    {
        yield 'imported class' => ['use App\Services\HistoricMedia\MediaRunCustody;', true];
        yield 'method call' => ['if ($log->isImportedFromHistoricBundle()) { return; }', true];
        yield 'variable' => ['$isHistoric = true;', true];
        yield 'metadata key' => ['$run->raw["historic_import"] ?? null;', true];
        yield 'config key' => ["config('media-processing.historic.queue');", true];

        yield 'comment' => ['/** Historic runs hit this in August. */ // historic', false];
        yield 'sentence' => ["throw new RuntimeException('The historic import is paused.');", false];
        yield 'ordinary code' => ['$history = $run->history();', false];
    }

    /**
     * @return list<string>
     */
    private function sharedFilesThatKnowAboutTheImport(): array
    {
        $found = array_keys(array_filter($this->sharedFiles(), $this->knowsAboutTheImport(...)));
        sort($found);

        return $found;
    }

    /**
     * @return array<string, string> source by path
     */
    private function sharedFiles(): array
    {
        $root = dirname(__DIR__, 3).'/';
        $sources = [];

        foreach (self::SHARED_FOLDERS as $folder) {
            $before = count($sources);

            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.$folder, FilesystemIterator::SKIP_DOTS)) as $file) {
                $path = substr((string) $file, strlen($root));

                if (str_ends_with($path, '.php') && ! str_starts_with($path, 'bootstrap/cache/') && ! $this->belongsToTheImport($path)) {
                    $sources[$path] = (string) file_get_contents((string) $file);
                }
            }

            $this->assertGreaterThan($before, count($sources), "No code found in {$folder}: has it moved?");
        }

        return $sources;
    }

    private function timesAsked(string $source): int
    {
        $pattern = '/(?<![A-Za-z0-9_])('.implode('|', self::QUESTIONS).')(?![A-Za-z0-9_])/';
        $asked = 0;

        foreach (PhpToken::tokenize($source) as $token) {
            $asked += $token->isIgnorable() ? 0 : (int) preg_match_all($pattern, $token->text);
        }

        return $asked;
    }

    private function belongsToTheImport(string $path): bool
    {
        if (str_contains($path, 'Historic')) {
            return true;
        }

        foreach (self::IMPORT_FOLDERS as $folder) {
            if (str_starts_with($path, $folder)) {
                return true;
            }
        }

        return false;
    }

    private function knowsAboutTheImport(string $source): bool
    {
        foreach (PhpToken::tokenize($source) as $token) {
            if ($token->isIgnorable() || stripos($token->text, 'historic') === false) {
                continue;
            }

            if (! $token->is(T_CONSTANT_ENCAPSED_STRING) && ! $token->is(T_ENCAPSED_AND_WHITESPACE)) {
                return true;
            }

            if (preg_match('/^[\'"]?[\w.:\-\/]+[\'"]?$/', $token->text) === 1) {
                return true;
            }
        }

        return false;
    }
}
