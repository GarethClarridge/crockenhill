<?php

declare(strict_types=1);

namespace Tests\Integration\Actions;

use App\Actions\FlagSermonRecutShortening;
use App\Enums\ProcessingIntent;
use App\Enums\SermonService;
use App\Enums\TalkType;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Services\Media\ExtractedMediaDurationProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FlagSermonRecutShorteningTest extends TestCase
{
    use RefreshDatabase;

    private MediaProcessingLog $run;

    private ServiceSection $section;

    private Sermon $incumbent;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        config(['media-processing.storage.sermon_disk' => 'public']);

        $this->incumbent = Sermon::factory()->create([
            'date' => '2005-06-12', 'service' => SermonService::Evening, 'content_type' => TalkType::Sermon,
            'audio_file_path' => 'sermons/audio/2005/06/old.mp3', 'asset_disk' => 'public',
        ]);
        Storage::disk('public')->put('sermons/audio/2005/06/old.mp3', 'old recording');
        $this->run = MediaProcessingLog::factory()->audio()->create([
            'processing_intent' => ProcessingIntent::WholeService,
            'extracted_date' => '2005-06-12', 'extracted_service' => SermonService::Evening,
        ]);
        $this->section = ServiceSection::factory()->create([
            'media_processing_log_id' => $this->run->id, 'section_type' => 'sermon',
            'needs_manual_review' => false, 'metadata' => ['confidence_level' => 'high'],
        ]);
    }

    #[Test]
    public function a_recut_much_shorter_than_the_published_file_is_held(): void
    {
        $this->oldFileMeasures(2800.0);

        $assessment = app(FlagSermonRecutShortening::class)($this->run, 2400.0);

        $this->assertTrue($assessment['held']);
        $this->assertSame(400.0, $assessment['lost_seconds']);
        $this->assertSame('measured_file', $assessment['old_duration_basis']);
        $this->assertContains(FlagSermonRecutShortening::FLAG, $this->section->fresh()->metadata->toArray()['review_flags']);
        $this->assertTrue($this->section->fresh()->needs_manual_review);
        $this->assertEquals($assessment, $this->run->fresh()->processing_metadata->toArray()['recut_shortening']);
    }

    #[Test]
    public function trimming_chatter_from_the_ends_is_not_held(): void
    {
        $this->oldFileMeasures(2800.0);

        $this->assertFalse(app(FlagSermonRecutShortening::class)($this->run, 2700.0)['held']);
        $this->assertFalse($this->section->fresh()->needs_manual_review);
    }

    #[Test]
    public function a_large_share_of_a_short_recording_needs_the_minutes_as_well(): void
    {
        $this->oldFileMeasures(600.0);

        $this->assertFalse(app(FlagSermonRecutShortening::class)($this->run, 500.0)['held'], '100 s is a sixth of the file but under the minutes bar.');
    }

    #[Test]
    public function an_old_recording_that_cannot_be_measured_holds_the_recut(): void
    {
        Storage::disk('public')->delete('sermons/audio/2005/06/old.mp3');

        $assessment = app(FlagSermonRecutShortening::class)($this->run, 2700.0);

        $this->assertTrue($assessment['held']);
        $this->assertSame('unassessable', $assessment['old_duration_basis']);
    }

    #[Test]
    public function the_intakes_measurement_of_the_incumbents_bytes_stands_in_for_a_file_this_machine_lacks(): void
    {
        Storage::disk('public')->delete('sermons/audio/2005/06/old.mp3');
        $this->run->update(['processing_metadata' => ['incumbent_recording' => [
            'sermon_id' => $this->incumbent->id, 'duration_seconds' => 2750.0, 'sha256' => str_repeat('a', 64),
        ]]]);

        $assessment = app(FlagSermonRecutShortening::class)($this->run->fresh(), 2700.0);

        $this->assertFalse($assessment['held']);
        $this->assertSame('intake_measurement:'.str_repeat('a', 64), $assessment['old_duration_basis']);
    }

    #[Test]
    public function a_service_with_no_sermon_yet_is_not_a_recut(): void
    {
        $this->incumbent->delete();

        $this->assertNull(app(FlagSermonRecutShortening::class)($this->run, 2700.0));
        $this->assertFalse($this->section->fresh()->needs_manual_review);
    }

    #[Test]
    public function a_recut_back_within_the_bar_withdraws_the_hold(): void
    {
        $this->oldFileMeasures(2800.0);
        app(FlagSermonRecutShortening::class)($this->run, 2000.0);

        app(FlagSermonRecutShortening::class)($this->run->fresh(), 2790.0);

        $this->assertNotContains(FlagSermonRecutShortening::FLAG, $this->section->fresh()->metadata->toArray()['review_flags'] ?? []);
    }

    private function oldFileMeasures(float $seconds): void
    {
        $probe = $this->createStub(ExtractedMediaDurationProbe::class);
        $probe->method('durationOf')->willReturn($seconds);
        $this->app->instance(ExtractedMediaDurationProbe::class, $probe);
    }
}
