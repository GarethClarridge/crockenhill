<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Actions\MarkPlayedRecordingSongs;
use App\Jobs\MarkPlayedRecordings;
use App\Models\MediaProcessingLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MarkPlayedRecordingsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_marks_the_runs_played_recordings(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create();

        $this->mock(MarkPlayedRecordingSongs::class, function (MockInterface $mock) use ($run): void {
            $mock->shouldReceive('__invoke')->once()->withArgs(fn (MediaProcessingLog $given): bool => $given->is($run))->andReturn(['marked' => [5 => [9]]]);
        });

        app()->call([new MarkPlayedRecordings($run), 'handle']);
    }

    /** A recording left unmarked only makes a clip, so a failed check never fails the run. */
    #[Test]
    public function a_failed_check_does_not_fail_the_run(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create();

        $this->mock(MarkPlayedRecordingSongs::class, function (MockInterface $mock): void {
            $mock->shouldReceive('__invoke')->once()->andThrow(new \RuntimeException('RMS log unreadable'));
        });

        app()->call([new MarkPlayedRecordings($run), 'handle']);

        $this->addToAssertionCount(1);
    }
}
