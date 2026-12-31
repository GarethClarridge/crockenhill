<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A run's metadata is one column with many writers, so a job that saves its own copy of the whole
 * column throws away whatever was recorded since it read it. A write to a stored run goes through
 * `MediaProcessingLog::writeProcessingMetadata()` instead (#1506).
 */
class ProcessingMetadataWritersTest extends TestCase
{
    /** Columns set without it: how many times in each file, and why that is safe. */
    private const array ALLOWED = [
        // The writer itself (which first reads the stored value), and the model's cast.
        'Models/MediaProcessingLog.php' => 3,
        // A run being created, so nothing is stored yet.
        'Services/HistoricMedia/HistoricAudioServiceDispatcher.php' => 1,
        'Services/HistoricMedia/HistoricMediaGraphPersister.php' => 1,
        'Services/Media/Video/HistoricVideoImporter.php' => 2,
        'Services/Processing/ProcessingInitiator.php' => 1,
        'Services/Processing/UnifiedMediaProcessor.php' => 2,
        'Services/Sermon/LegacySermonImporter.php' => 1,
        'Services/Sermon/LivestreamSegmentationService.php' => 1,
        // A list of columns and a status report, not writes.
        'Actions/GetMediaProcessingStatus.php' => 1,
        'Services/HistoricMedia/HistoricNormalOutputContract.php' => 1,
        // A row already read from the database, cut down for a report.
        'Services/Import/ProductionCensusExporter.php' => 1,
        // An inbound email's column of the same name, not a run's.
        'Actions/InboundEmail/RejectInboundEmail.php' => 1,
        'Actions/InboundEmail/ReparseInboundEmail.php' => 1,
        'Console/Commands/ImportOosArchiveCommand.php' => 3,
        'Console/Commands/RecompileOosArchiveParseCacheCommand.php' => 1,
        'Http/Controllers/Api/MailgunInboundWebhookController.php' => 1,
        'Jobs/ProcessInboundOosEmail.php' => 1,
        'Models/InboundEmail.php' => 1,
        'Services/Email/BackfillOosArchiveIgnoredLines.php' => 1,
        'Services/Email/InboundEmailImportService.php' => 3,
        'Services/Email/OosArchiveAssertionBundle.php' => 1,
    ];

    #[Test]
    public function a_stored_runs_metadata_is_only_written_through_its_writer(): void
    {
        $found = [];

        foreach (Finder::create()->files()->in(dirname(__DIR__, 3).'/app')->name('*.php') as $file) {
            $writes = preg_match_all(
                '/[\'"]processing_metadata(?:->[^\'"]*)?[\'"]\s*(?:=>|\]\s*=[^=>])|->processing_metadata(?:\[[^\]]*\])*\s*=[^=>]/',
                $file->getContents(),
            );

            if ($writes > 0) {
                $found[str_replace(DIRECTORY_SEPARATOR, '/', $file->getRelativePathname())] = $writes;
            }
        }

        ksort($found);
        $allowed = self::ALLOWED;
        ksort($allowed);

        $this->assertSame($allowed, $found, 'Write a stored run\'s metadata with MediaProcessingLog::writeProcessingMetadata().');
    }
}
