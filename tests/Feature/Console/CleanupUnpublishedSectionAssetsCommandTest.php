<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\ServiceSectionPublicationStatus;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\TestCase;

class CleanupUnpublishedSectionAssetsCommandTest extends TestCase
{
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    #[Test]
    public function it_does_not_delete_files_in_dry_run_mode(): void
    {
        Storage::fake('public');
        Storage::fake('local');

        config([
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.storage.temp_disk' => 'local',
        ]);

        $section = ServiceSection::factory()->create([
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'published_sermon_id' => null,
            'extracted_video_path' => 'sermons/sections/70/video.mp4',
            'extracted_audio_path' => 'sermons/audio/section-70.mp3',
            'extracted_at' => now()->subHours(72),
            'unpublished_expires_at' => now()->subHour(),
        ]);

        Storage::disk('public')->put('sermons/sections/70/video.mp4', 'video');
        Storage::disk('public')->put('sermons/audio/section-70.mp3', 'audio');

        $this->artisan('media:cleanup-unpublished-section-assets', ['--dry-run' => true])
            ->expectsOutputToContain('DRY RUN enabled')
            ->assertSuccessful();

        $section->refresh();
        $this->assertNotNull($section->extracted_video_path);
        $this->assertNotNull($section->extracted_audio_path);
        Storage::disk('public')->assertExists('sermons/sections/70/video.mp4');
        Storage::disk('public')->assertExists('sermons/audio/section-70.mp3');
    }

    #[Test]
    public function it_deletes_expired_unpublished_assets_and_clears_columns(): void
    {
        Storage::fake('public');
        Storage::fake('local');

        config([
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.storage.temp_disk' => 'local',
        ]);

        $section = ServiceSection::factory()->create([
            'publication_status' => ServiceSectionPublicationStatus::Approved->value,
            'published_sermon_id' => null,
            'extracted_video_path' => 'sermons/sections/71/video.mp4',
            'extracted_audio_path' => 'sermons/audio/section-71.mp3',
            'extracted_at' => now()->subHours(72),
            'unpublished_expires_at' => now()->subHour(),
        ]);

        Storage::disk('public')->put('sermons/sections/71/video.mp4', 'video');
        Storage::disk('public')->put('sermons/audio/section-71.mp3', 'audio');

        $this->artisan('media:cleanup-unpublished-section-assets')->assertSuccessful();

        $section->refresh();
        $this->assertNull($section->extracted_video_path);
        $this->assertNull($section->extracted_audio_path);
        $this->assertNull($section->extracted_at);
        $this->assertNull($section->unpublished_expires_at);
        Storage::disk('public')->assertMissing('sermons/sections/71/video.mp4');
        Storage::disk('public')->assertMissing('sermons/audio/section-71.mp3');
    }

    #[Test]
    public function it_transitions_approved_section_to_not_applicable_instead_of_leaving_it_dangling(): void
    {
        Storage::fake('public');
        Storage::fake('local');

        config([
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.storage.temp_disk' => 'local',
        ]);

        $section = ServiceSection::factory()->create([
            'publication_status' => ServiceSectionPublicationStatus::Approved->value,
            'published_sermon_id' => null,
            'extracted_video_path' => 'sermons/sections/72/video.mp4',
            'extracted_audio_path' => 'sermons/audio/section-72.mp3',
            'extracted_at' => now()->subHours(72),
            'unpublished_expires_at' => now()->subHour(),
        ]);

        Storage::disk('public')->put('sermons/sections/72/video.mp4', 'video');
        Storage::disk('public')->put('sermons/audio/section-72.mp3', 'audio');

        $this->artisan('media:cleanup-unpublished-section-assets')->assertSuccessful();

        $section->refresh();
        $this->assertEquals(ServiceSectionPublicationStatus::NotApplicable, $section->publication_status);
    }

    #[Test]
    public function it_records_audit_metadata_on_cleanup(): void
    {
        Storage::fake('public');
        Storage::fake('local');

        config([
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.storage.temp_disk' => 'local',
        ]);

        $section = ServiceSection::factory()->create([
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'published_sermon_id' => null,
            'extracted_video_path' => 'sermons/sections/73/video.mp4',
            'extracted_audio_path' => 'sermons/audio/section-73.mp3',
            'extracted_at' => now()->subHours(72),
            'unpublished_expires_at' => now()->subHour(),
        ]);

        $this->artisan('media:cleanup-unpublished-section-assets')->assertSuccessful();

        $section->refresh();
        $metadata = $section->metadata?->toArray() ?? [];
        $this->assertEquals(ServiceSectionPublicationStatus::NotApplicable, $section->publication_status);
        $this->assertArrayHasKey('cleanup', $metadata);
        $this->assertEquals('asset_expiry', $metadata['cleanup']['reason']);
        $this->assertEquals('scheduler', $metadata['cleanup']['cleaned_by']);
        $this->assertArrayHasKey('cleaned_at', $metadata['cleanup']);
    }

    /**
     * IR11. The importer records no disk on a section, so the clean-up looked for the clip on the
     * public disk, missed it, and blanked the row: the file was stranded and the exact audit failed.
     * The row is what is asserted, because the file alone survived the fault.
     */
    #[Test]
    public function an_imported_section_keeps_its_clip_and_its_state(): void
    {
        $this->fakeSectionDisks();
        $run = MediaProcessingLog::factory()->create();
        $run->forceFill(['historic_import_operation_id' => $this->createHistoricImportOperation()->id])->save();
        $section = $this->rejectedSection(74, null, $run);
        Storage::disk('historic_quarantine')->put('sermons/sections/74/video.mp4', 'video');
        $before = $section->getAttributes();

        $this->artisan('media:cleanup-unpublished-section-assets')->assertSuccessful();

        $this->assertSame($before, $section->refresh()->getAttributes());
        Storage::disk('historic_quarantine')->assertExists('sermons/sections/74/video.mp4');
    }

    #[Test]
    public function a_section_held_in_quarantine_is_left_alone(): void
    {
        $this->fakeSectionDisks();
        $section = $this->rejectedSection(75, 'historic_quarantine');
        Storage::disk('historic_quarantine')->put('sermons/sections/75/video.mp4', 'video');
        $before = $section->getAttributes();

        $this->artisan('media:cleanup-unpublished-section-assets')->assertSuccessful();

        $this->assertSame($before, $section->refresh()->getAttributes());
        Storage::disk('historic_quarantine')->assertExists('sermons/sections/75/video.mp4');
    }

    #[Test]
    public function an_ordinary_rejected_section_is_still_cleaned(): void
    {
        $this->fakeSectionDisks();
        $withoutDisk = $this->rejectedSection(76, null);
        $onPublicDisk = $this->rejectedSection(77, 'public');
        Storage::disk('public')->put('sermons/sections/76/video.mp4', 'video');
        Storage::disk('public')->put('sermons/sections/77/video.mp4', 'video');

        $this->artisan('media:cleanup-unpublished-section-assets')->assertSuccessful();

        foreach ([76 => $withoutDisk, 77 => $onPublicDisk] as $number => $section) {
            $this->assertSame(ServiceSectionPublicationStatus::NotApplicable, $section->refresh()->publication_status);
            $this->assertNull($section->extracted_video_path);
            Storage::disk('public')->assertMissing("sermons/sections/{$number}/video.mp4");
        }
    }

    private function fakeSectionDisks(): void
    {
        config([
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.historic_quarantine_disk' => 'historic_quarantine',
        ]);
        Storage::fake('public');
        Storage::fake('local');
        Storage::fake('historic_quarantine');
    }

    /** Rejected three days after extraction with no expiry of its own, as an imported section arrives. */
    private function rejectedSection(int $number, ?string $disk, ?MediaProcessingLog $run = null): ServiceSection
    {
        return ServiceSection::factory()->create([
            ...($run === null ? [] : ['media_processing_log_id' => $run->id]),
            'publication_status' => ServiceSectionPublicationStatus::Rejected->value,
            'published_sermon_id' => null,
            'asset_disk' => $disk,
            'extracted_video_path' => "sermons/sections/{$number}/video.mp4",
            'extracted_audio_path' => "sermons/audio/section-{$number}.mp3",
            'extracted_at' => now()->subHours(72),
            'unpublished_expires_at' => null,
        ])->refresh();
    }
}
