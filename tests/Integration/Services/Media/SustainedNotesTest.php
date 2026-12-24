<?php

declare(strict_types=1);

namespace Tests\Integration\Services\Media;

use App\Models\MediaProcessingLog;
use App\Services\Media\Audio\SustainedNotes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class SustainedNotesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_service_is_measured_once_and_read_back(): void
    {
        $log = $this->log();
        $commands = [];
        Process::fake(function (PendingProcess $process) use (&$commands) {
            $commands[] = $process->command;

            return Process::result($this->track([3, 3, 3, 25, 25, 25, 25, 25, 25, 25, 3, 3, 3, 3]));
        });
        $notes = app(SustainedNotes::class);

        $this->assertTrue($notes->prepare($log)['measured']);
        $this->assertFalse($notes->prepare($log->fresh())['measured']);

        $this->assertCount(1, $commands);
        $this->assertSame(['python3', base_path('scripts/measure_sustained_notes.py')], array_slice($commands[0], 0, 2));
        $track = $notes->read($log->fresh());
        $this->assertNotNull($track);
        $this->assertEqualsWithDelta(0.9, $track->musicStopsAfter(0.5, 1.3), 0.001);
        $this->assertEqualsWithDelta(0.3, $track->musicStartsBefore(0.5, 0.0), 0.001);
    }

    #[Test]
    public function a_track_measured_from_other_audio_is_not_this_runs(): void
    {
        $log = $this->log();
        Process::fake(fn () => Process::result($this->track([25, 25, 25])));
        app(SustainedNotes::class)->prepare($log);
        $this->assertNotNull(app(SustainedNotes::class)->read($log->fresh()));

        $log->fresh()->writeProcessingMetadata(static fn (array $metadata): array => [...$metadata,
            'service_artifacts' => [...$metadata['service_artifacts'], ['kind' => 'audio', 'disk' => 'local', 'path' => 'service-audio/newer.mp3']]]);

        $this->assertNull(app(SustainedNotes::class)->read($log->fresh()));
    }

    #[Test]
    #[TestWith(['', 1])]
    #[TestWith(['not json', 0])]
    #[TestWith(['{"frame_seconds":0.1,"audio_seconds":10,"notes":[]}', 0])]
    public function a_failed_measurement_banks_nothing(string $output, int $exitCode): void
    {
        $log = $this->log();
        Process::fake(fn () => Process::result($output, 'could not decode', $exitCode));

        try {
            app(SustainedNotes::class)->prepare($log);
        } catch (RuntimeException) {
            $this->assertNull(app(SustainedNotes::class)->read($log->fresh()));

            return;
        }

        $this->fail('A failed measurement must not pass.');
    }

    /** @param  list<int>  $notes */
    private function track(array $notes): string
    {
        return json_encode(['frame_seconds' => 0.1, 'audio_seconds' => count($notes) / 10, 'notes' => $notes], JSON_THROW_ON_ERROR);
    }

    private function log(): MediaProcessingLog
    {
        Storage::fake('local');
        config(['media-processing.storage.service_artifact_disk' => 'local']);
        Storage::disk('local')->put('service-audio/test.mp3', 'mp3');
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 5000]);
        $log->writeProcessingMetadata(static fn (array $metadata): array => [...$metadata,
            'service_artifacts' => [['kind' => 'audio', 'disk' => 'local', 'path' => 'service-audio/test.mp3']]]);

        return $log->fresh();
    }
}
