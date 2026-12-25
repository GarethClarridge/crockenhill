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
 * run is historic (G30, #1503). This lists every shared file that still does, and refuses new ones.
 *
 * It is a text check: any class, method, variable or key with "historic" in its name counts, except
 * in comments and in sentences. It cannot see a check made through a neutral name, and it does not
 * notice a second check added to a file already listed.
 */
class HistoricImportStaysSeparateTest extends TestCase
{
    /** Code that may know about the import: anything with "Historic" in its path, and commands run by hand. */
    private const array IMPORT_FOLDERS = ['Services/Import/', 'Console/Commands/'];

    /**
     * Shared files that still know about the import. This list may only get shorter.
     *
     * @var list<string>
     */
    private const array STILL_KNOW_ABOUT_THE_IMPORT = [
        'Actions/BackfillAudioTimeline.php',
        'Actions/ExtractForCorpusRerun.php',
        'Actions/FlagSermonRecutShortening.php',
        'Actions/HoldSectionForContentReview.php',
        'Actions/Publication/ApproveSectionForPublication.php',
        'Actions/Publication/ReplacePublishedTalk.php',
        'Actions/RecomposeForCorpusRerun.php',
        'Actions/RecordSermonWithoutRecording.php',
        'Actions/RedetectForCorpusRerun.php',
        'Actions/RedetectStructureOnRecoveredEvidence.php',
        'Actions/RetranscribeForCorpusRerun.php',
        'Actions/ServiceReview/ResumeAnsweredEnsembleReview.php',
        'Actions/ServiceReview/ResumeAnsweredSermonComposition.php',
        'Actions/ServiceReview/SaveServiceSection.php',
        'Actions/WithdrawCorpusRerunRound.php',
        'Data/ProcessingMetadata.php',
        'Data/SermonCreationOptions.php',
        'Enums/ProcessingStep.php',
        'Http/Controllers/Admin/ServiceArtifactAudioController.php',
        'Http/Controllers/Admin/ServiceSectionCandidateMediaController.php',
        'Http/Controllers/SongVideoController.php',
        'Jobs/AnalyzeSegments.php',
        'Jobs/AutoPublishServiceSection.php',
        'Jobs/CleanupTemporaryFiles.php',
        'Jobs/DetectServiceStructure.php',
        'Jobs/ExtractSermon.php',
        'Jobs/PrepareSectionPublicationCandidates.php',
        'Jobs/PublishWeeklySermon.php',
        'Jobs/RecheckUnresolvedTalkSpeakers.php',
        'Jobs/ReconcileServiceSections.php',
        'Jobs/RecordCorpusRerunTranscription.php',
        'Jobs/SendCompletionNotification.php',
        'Jobs/StoreSermonVideo.php',
        'Jobs/SubmitToProcessing.php',
        'Livewire/Admin/ChurchServices/Concerns/ReviewsServiceSections.php',
        'Models/MediaProcessingLog.php',
        'Models/Sermon.php',
        'Models/SermonRedirect.php',
        'Models/SongUsageReport.php',
        'Models/SongVideo.php',
        'Providers/AppServiceProvider.php',
        'Providers/ChurchServiceDomainServiceProvider.php',
        'Queries/ServiceReviewCohortQuery.php',
        'Services/ChurchService/ChurchServiceConvergenceAuditor.php',
        'Services/ChurchService/ChurchServiceConvergenceBundleImporter.php',
        'Services/ChurchService/ChurchServiceCorpusCompleteness.php',
        'Services/ChurchService/ChurchServiceCorpusExpectation.php',
        'Services/ChurchService/ChurchServiceCorpusMembership.php',
        'Services/ChurchService/ChurchServiceProjector.php',
        'Services/ChurchService/CurrentEraChurchServiceReprojection.php',
        'Services/ChurchService/ExtractedSectionMediaChecker.php',
        'Services/ChurchService/ItemGroundTruthArmComparison.php',
        'Services/ChurchService/OutputEdgeCheck.php',
        'Services/ChurchService/SectionPublication/PublishedSectionReconciler.php',
        'Services/ChurchService/SectionPublication/SongBoundaryEvidenceBackfill.php',
        'Services/ChurchService/SectionPublication/SongPublicationHandler.php',
        'Services/ChurchService/SectionPublication/SongPublicationReviewPolicy.php',
        'Services/ChurchService/SectionPublication/TalkPublicationHandler.php',
        'Services/ChurchService/ServiceAuditPacket.php',
        'Services/ChurchService/ServiceSectionSyncService.php',
        'Services/ChurchService/SourceAdapters/LivestreamSourceAdapter.php',
        'Services/ChurchService/Structure/EnsembleReviewGate.php',
        'Services/ChurchService/Structure/ServiceStructureEnsembleRunner.php',
        'Services/ChurchService/Structure/ValidationContext.php',
        'Services/DetectorEvaluation/BankedRunInputs.php',
        'Services/DetectorEvaluation/FreezeDetectorCaseBook.php',
        'Services/DetectorEvaluation/SoundStageFlagRecompute.php',
        'Services/Email/FreezeOosSemanticEvaluationCorpus.php',
        'Services/Email/InboundEmailImportService.php',
        'Services/Email/OosArchiveAssertionBundle.php',
        'Services/Email/OosParserArmRunner.php',
        'Services/Media/Audio/AudioCompressionService.php',
        'Services/Media/Audio/ServiceTranscriptRedecoder.php',
        'Services/Media/Audio/ServiceTranscriptRepetitionScreen.php',
        'Services/Media/Audio/SupersededTranscriptFallback.php',
        'Services/Media/Audio/TranscriptRedecodeReport.php',
        'Services/Media/ExtractedMediaDurationProbe.php',
        'Services/Media/MediaDiskReachability.php',
        'Services/Media/PacketCountedMediaDuration.php',
        'Services/Media/RecordedVideoOutput.php',
        'Services/Media/Video/VideoExtractionService.php',
        'Services/Media/Video/VideoStorageService.php',
        'Services/Monitoring/Checks/UnfinishedRecordingsCheck.php',
        'Services/Processing/MediaProcessingRunTransitionService.php',
        'Services/Processing/ProcessingNotificationRouter.php',
        'Services/Processing/ProcessingPhaseRegistry.php',
        'Services/Processing/ProcessingPipelineBuilder.php',
        'Services/Processing/ProcessingRunFailureHandler.php',
        'Services/Processing/ProcessingRunOrchestrator.php',
        'Services/Processing/UnifiedMediaProcessor.php',
        'Services/Sermon/LivestreamSegmentationService.php',
        'Services/Sermon/SermonCreationService.php',
        'Services/Sermon/SermonStorageService.php',
        'Services/Sermon/WeeklyPublicationGate.php',
        'Services/Song/SongVideoService.php',
        'Support/MediaAssetPath.php',
        'Support/SermonTextRegenerationDebt.php',
    ];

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
        $app = dirname(__DIR__, 3).'/app/';
        $found = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app, FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = substr((string) $file, strlen($app));

            if (! str_ends_with($path, '.php') || $this->belongsToTheImport($path)) {
                continue;
            }

            if ($this->knowsAboutTheImport((string) file_get_contents((string) $file))) {
                $found[] = $path;
            }
        }

        $this->assertNotEmpty(glob($app.'*'), 'No app code found: has the folder moved?');
        sort($found);

        return $found;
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
