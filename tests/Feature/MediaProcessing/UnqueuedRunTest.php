<?php

declare(strict_types=1);

namespace Tests\Feature\MediaProcessing;

use App\Enums\ProcessingStatus;
use App\Models\MediaProcessingLog;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Services\Processing\UnifiedMediaProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

/**
 * A run row is written before its jobs are queued. When the queue refused them the row stayed `pending`
 * for ever, still holding the upload's deduplication key: uploading the file again was answered with the
 * dead run, and only a failed or cancelled run can be retried (#1460).
 */
class UnqueuedRunTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::extend('unavailable', fn (): ConnectorInterface => new class implements ConnectorInterface
        {
            public function connect(array $config): never
            {
                throw new RuntimeException('Queue unavailable');
            }
        });
        config(['queue.connections.unavailable' => ['driver' => 'unavailable'], 'queue.default' => 'unavailable']);
    }

    #[Test]
    #[TestWith(['audio'])]
    #[TestWith(['video'])]
    #[TestWith(['livestream'])]
    public function a_run_the_queue_refuses_is_failed_and_not_left_waiting(string $type): void
    {
        $run = MediaProcessingLog::factory()->{$type}()->pending()->create(['dedup_key' => 'upload-key']);

        try {
            app(ProcessingRunOrchestrator::class)->start($run);
            $this->fail('The caller must still hear that the queue refused the run.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Queue unavailable', $exception->getMessage());
        }

        $run->refresh();
        $this->assertSame(ProcessingStatus::Failed, $run->status);
        $this->assertNull($run->dedup_key);
    }

    #[Test]
    public function the_same_file_can_be_uploaded_again_once_the_queue_is_back(): void
    {
        Storage::fake(config('media-processing.storage.sermon_disk'));
        $upload = fn (): UploadedFile => UploadedFile::fake()->create('2026-12-20-am.mp3', 64, 'audio/mpeg');

        $refused = app(UnifiedMediaProcessor::class)->process('audio', $upload());
        $this->assertFalse($refused->success);

        Bus::fake();
        $accepted = app(UnifiedMediaProcessor::class)->process('audio', $upload());

        $this->assertTrue($accepted->success);
        $this->assertStringNotContainsString('Duplicate', $accepted->message);
        $this->assertSame(
            [ProcessingStatus::Failed, ProcessingStatus::Pending],
            MediaProcessingLog::query()->orderBy('id')->get()->pluck('status')->all(),
        );
    }

    #[Test]
    #[TestWith(['audio'])]
    #[TestWith(['livestream'])]
    public function a_retry_the_queue_refuses_can_be_retried_again(string $type): void
    {
        $run = MediaProcessingLog::factory()->{$type}()->failed()->create(['current_step' => "{$type}_processing_initiated"]);

        $this->assertFalse(app(ProcessingRunOrchestrator::class)->retry($run)->success);

        $this->assertSame(ProcessingStatus::Failed, $run->refresh()->status);
    }
}
