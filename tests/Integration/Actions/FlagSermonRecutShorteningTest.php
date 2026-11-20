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

    /**
     * Review finding 3: a paired tape's first cut, before submission links the sermon, meets two
     * rows for its date and service. The identity binding names the survivor (here the second
     * part, as in 323/322) and the intake measured its bytes, so the cut is still assessed.
     */
    #[Test]
    public function a_paired_tapes_first_cut_is_assessed_against_its_bound_survivor(): void
    {
        $survivor = Sermon::factory()->create([
            'date' => '2005-06-12', 'service' => SermonService::Evening, 'content_type' => TalkType::Sermon,
            'audio_file_path' => 'sermons/audio/2005/06/survivor.mp3', 'asset_disk' => 'public',
        ]);
        $this->run->update(['processing_metadata' => [
            'sermon_binding' => ['main_sermon_id' => $survivor->id, 'absorbed_sermon_ids' => [$this->incumbent->id], 'linked_section_sermon_ids' => []],
            'incumbent_recording' => ['sermon_id' => $survivor->id, 'duration_seconds' => 2900.0, 'sha256' => str_repeat('b', 64)],
        ]]);

        $assessment = app(FlagSermonRecutShortening::class)($this->run->fresh(), 2300.0);

        $this->assertNotNull($assessment, 'Two rows for the date no longer stop the check.');
        $this->assertSame($survivor->id, $assessment['incumbent_sermon_id']);
        $this->assertTrue($assessment['held']);
        $this->assertSame(600.0, $assessment['lost_seconds']);
    }

    /**
     * The operator's identity bindings declare the archive row the audio-only run stands in for.
     * That row's recording is a whole side nobody hears, and the ruling is that the pipeline's cut
     * replaces it, so a shorter cut is expected and not held. The loss is still recorded.
     */
    #[Test]
    public function a_cut_bound_to_an_archive_row_by_the_identity_bindings_is_recorded_but_not_held(): void
    {
        $this->oldFileMeasures(2900.0);
        $this->run->update(['processing_metadata' => [
            'sermon_binding' => ['main_sermon_id' => $this->incumbent->id, 'source' => 'audio_only_identity_bindings'],
        ]]);

        $assessment = app(FlagSermonRecutShortening::class)($this->run->fresh(), 2000.0);

        $this->assertFalse($assessment['held']);
        $this->assertSame('archive_binding', $assessment['waived'] ?? null);
        $this->assertSame(900.0, $assessment['lost_seconds']);
        $this->assertNotContains(FlagSermonRecutShortening::FLAG, $this->section->fresh()->metadata->toArray()['review_flags'] ?? []);
        $this->assertFalse($this->section->fresh()->needs_manual_review);
    }

    #[Test]
    public function a_binding_from_anywhere_else_still_holds_a_much_shorter_cut(): void
    {
        $this->oldFileMeasures(2900.0);
        $this->run->update(['processing_metadata' => [
            'sermon_binding' => ['main_sermon_id' => $this->incumbent->id, 'source' => 'something_else'],
        ]]);

        $this->assertTrue(app(FlagSermonRecutShortening::class)($this->run->fresh(), 2000.0)['held']);
    }

    #[Test]
    public function the_incumbent_is_hashed_when_it_is_measured(): void
    {
        $this->oldFileMeasures(2800.0);

        $measured = app(FlagSermonRecutShortening::class)->measureIncumbent($this->run);

        $this->assertSame(hash('sha256', 'old recording'), $measured['sha256'] ?? null);
        $this->assertSame(2800.0, $measured['duration_seconds'] ?? null);
    }

    /**
     * The comparison made before the cut stands, even when the published key has since changed.
     */
    #[Test]
    public function the_assessment_uses_the_measurement_taken_before_the_cut(): void
    {
        $this->oldFileMeasures(2800.0);
        $before = app(FlagSermonRecutShortening::class)->measureIncumbent($this->run);
        Storage::disk('public')->put('sermons/audio/2005/06/old.mp3', 'the re-cut, written over the old key');
        $this->oldFileMeasures(2400.0);

        $assessment = app(FlagSermonRecutShortening::class)($this->run, 2400.0, $before);

        $this->assertTrue($assessment['held'], 'Measured after the overwrite, the re-cut would have been compared with itself.');
        $this->assertSame(hash('sha256', 'old recording'), $assessment['incumbent_sha256']);
    }

    #[Test]
    public function an_acceptance_passes_only_the_comparison_it_was_given_for(): void
    {
        $this->oldFileMeasures(2800.0);
        $this->run->update(['processing_metadata' => [FlagSermonRecutShortening::ACCEPTANCE_KEY => [
            'incumbent_sermon_id' => $this->incumbent->id,
            'incumbent_sha256' => hash('sha256', 'old recording'),
            'new_duration_seconds' => 2400.0,
            'accepted_by_user_id' => 1,
        ]]]);

        $accepted = app(FlagSermonRecutShortening::class)($this->run->fresh(), 2400.4);
        $this->assertFalse($accepted['held']);
        $this->assertSame(1, $accepted['accepted']['accepted_by_user_id'] ?? null);
        $this->assertNotContains(FlagSermonRecutShortening::FLAG, $this->section->fresh()->metadata->toArray()['review_flags'] ?? []);

        $this->assertTrue(app(FlagSermonRecutShortening::class)($this->run->fresh(), 2100.0)['held'], 'A different cut is held again.');

        Storage::disk('public')->put('sermons/audio/2005/06/old.mp3', 'a different published recording');
        $this->assertTrue(app(FlagSermonRecutShortening::class)($this->run->fresh(), 2400.0)['held'], 'A different incumbent is held again.');
    }

    private function oldFileMeasures(float $seconds): void
    {
        $probe = $this->createStub(ExtractedMediaDurationProbe::class);
        $probe->method('durationOf')->willReturn($seconds);
        $this->app->instance(ExtractedMediaDurationProbe::class, $probe);
    }
}
