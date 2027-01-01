<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Processing;

use App\Enums\ProcessingStatus;
use App\Models\MediaProcessingLog;
use App\Services\Processing\ProcessingRunOrchestrator;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\TestCase;

/**
 * A run whose first job fails inside the `Queue::before` staging activation is
 * never marked, so it sits `pending`/`processing` with nothing queued. Before
 * 2026-09-03 `isRetryable()` rejected both states and the only recovery was to
 * force the row by hand. A weekly run stops the same way when its worker is killed (#1503).
 */
class StoppedRunRetryTest extends TestCase
{
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    #[Test]
    #[DataProvider('lanes')]
    public function a_run_that_stopped_with_nothing_queued_can_be_started_again(bool $historic): void
    {
        $this->fakeQueueDepth(0);
        Bus::fake();
        $run = $this->runIn($historic, ProcessingStatus::Processing);

        $this->assertTrue(app(ProcessingRunOrchestrator::class)->retry($run)->success);
        $this->assertSame(ProcessingStatus::Pending, $run->fresh()->status);
    }

    /**
     * The conservative half: a run really mid-flight holds a reserved job, so a
     * non-zero queue depth must still refuse the retry rather than dispatching a
     * second chain over live work.
     */
    #[Test]
    #[DataProvider('lanes')]
    public function it_still_refuses_a_run_while_anything_is_queued(bool $historic): void
    {
        $run = $this->runIn($historic, ProcessingStatus::Processing);

        foreach (['livestream-processing', config('media-processing.historic_import.stages.ffmpeg.queue')] as $busy) {
            $this->fakeQueueDepth(1, $busy);

            $this->assertSame('PROCESSING_NOT_FAILED', app(ProcessingRunOrchestrator::class)->retry($run)->errorCode, $busy);
        }
    }

    #[Test]
    #[DataProvider('lanes')]
    public function it_still_refuses_a_finished_run(bool $historic): void
    {
        $this->fakeQueueDepth(0);

        $result = app(ProcessingRunOrchestrator::class)->retry($this->runIn($historic, ProcessingStatus::Completed));

        $this->assertSame('PROCESSING_NOT_FAILED', $result->errorCode);
    }

    /** @return array<string, array{bool}> */
    public static function lanes(): array
    {
        return ['weekly' => [false], 'historic' => [true]];
    }

    private function runIn(bool $historic, ProcessingStatus $status): MediaProcessingLog
    {
        return MediaProcessingLog::factory()->audio()->create([
            'historic_import_operation_id' => $historic ? $this->createHistoricImportOperation()->id : null,
            'status' => $status,
            'current_step' => 'transcribing_audio',
        ]);
    }

    private function fakeQueueDepth(int $depth, ?string $queue = null): void
    {
        $connection = $this->createStub(QueueContract::class);
        $connection->method('size')->willReturnCallback(static fn (?string $name): int => $queue === null || $queue === $name ? $depth : 0);

        $factory = $this->createStub(QueueFactory::class);
        $factory->method('connection')->willReturn($connection);

        $this->app->instance(QueueFactory::class, $factory);
    }
}
