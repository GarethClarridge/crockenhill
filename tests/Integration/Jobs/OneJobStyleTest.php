<?php

declare(strict_types=1);

namespace Tests\Integration\Jobs;

use App\Jobs\ProcessingJob;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionNamedType;
use Tests\TestCase;

/**
 * There is one way to write a processing job: it extends ProcessingJob, and handle() states the
 * services it needs (#1507).
 */
class OneJobStyleTest extends TestCase
{
    use RefreshDatabase;

    private const int RUN_ID = 424242;

    private const int CHURCH_SERVICE_ID = 424243;

    /**
     * Where a job still fetches a service itself, and how often. The queue gives failed(), a static
     * dispatch helper and a serialised chain callback no services, so these cannot be injected.
     * This list may only get shorter.
     */
    private const array FETCHES_ITS_OWN_SERVICES = [
        'AnalyzeSegments.php' => 1, // onJobFailure()
        'AwaitHistoricSermonVideoStorage.php' => 1, // onJobFailure()
        'ExtractAudioFromVideo.php' => 1, // onJobFailure()
        'GenerateRmsLog.php' => 1, // onJobFailure()
        'GenerateThumbnail.php' => 1, // onJobFailure()
        'PrepareSectionPublicationCandidates.php' => 4, // onJobFailure(), two static helpers, a chain callback
        'ProcessingJob.php' => 2, // the step and run writers, which onJobFailure() also uses
        'SectionPublicationJob.php' => 1, // failed()
        'SendCompletionNotification.php' => 1, // onJobFailure()
        'StoreSermonVideo.php' => 1, // onJobFailure()
        'TranscribeAudio.php' => 1, // onJobFailure()
    ];

    #[Test]
    public function jobs_state_their_services_in_handle(): void
    {
        $found = [];

        foreach (glob(app_path('Jobs/*.php')) ?: [] as $file) {
            $count = preg_match_all('/(?<![\w>:$])(?:app|resolve)\(|\bApp::make/', (string) file_get_contents($file));

            if ($count > 0) {
                $found[basename($file)] = $count;
            }
        }

        $this->assertSame(
            self::FETCHES_ITS_OWN_SERVICES,
            $found,
            'Name the service as a typed handle() parameter instead. If a fetch has gone, shorten the list.',
        );
    }

    #[Test]
    public function every_job_about_a_processing_run_extends_processing_job(): void
    {
        $others = [];

        foreach (glob(app_path('Jobs/*.php')) ?: [] as $file) {
            $class = new ReflectionClass('App\\Jobs\\'.basename($file, '.php'));

            foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
                $type = $parameter->getType();

                if ($type instanceof ReflectionNamedType && $type->getName() === MediaProcessingLog::class
                    && ! $class->isSubclassOf(ProcessingJob::class)) {
                    $others[] = $class->getShortName();
                }
            }
        }

        $this->assertSame([], $others);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function queuedJobs(): array
    {
        $fixture = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/queue/jobs-queued-before-one-job-style.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        return array_map(
            static fn (string $name, string $payload): array => [$name, (string) base64_decode($payload, true)],
            array_combine(array_keys($fixture), array_keys($fixture)),
            $fixture,
        );
    }

    /**
     * The fixture holds each job as the code before this change serialised it. The run is cancelled,
     * so a job that stops for a cancelled run does no work.
     */
    #[Test]
    #[DataProvider('queuedJobs')]
    public function a_job_queued_by_the_old_code_still_runs(string $name, string $command): void
    {
        Mail::fake();
        $run = MediaProcessingLog::factory()->cancelled()->create(['id' => self::RUN_ID]);
        ChurchService::factory()->create(['id' => self::CHURCH_SERVICE_ID]);

        $job = unserialize($command);
        $this->assertInstanceOf('App\\Jobs\\'.$name, $job);
        $this->assertInstanceOf(ProcessingJob::class, $job);

        $property = (new ReflectionClass($job))->getProperty('processingLog');
        $this->assertTrue($run->is($property->getValue($job)));

        $payload = (string) json_encode([
            'uuid' => 'queued-before',
            'job' => CallQueuedHandler::class.'@call',
            'data' => ['commandName' => $job::class, 'command' => $command],
        ]);
        $queued = new SyncJob($this->app->make(Container::class), $payload, 'sync', 'sync');
        $queued->fire();

        $this->assertFalse($queued->hasFailed());
        $this->assertTrue($queued->isDeletedOrReleased());
    }
}
