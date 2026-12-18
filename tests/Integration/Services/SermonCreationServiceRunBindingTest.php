<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Data\SermonCreationOptions;
use App\Enums\SermonService;
use App\Enums\SermonSourceType;
use App\Enums\TalkType;
use App\Enums\TitleGenerationStrategy;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Services\Sermon\SermonCreationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * An occasion can hold two sermon rows (two sides of a tape, each once published
 * as its own sermon). A run bound to one of them re-cuts that one; the date and
 * service alone would pick either.
 */
class SermonCreationServiceRunBindingTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_main_sermon_re_cuts_the_bound_row_not_the_first_of_the_occasion(): void
    {
        $update = $this->sermon('Barnabas Fund update');
        $sermon = $this->sermon('The Lord my shepherd');
        $run = $this->boundRun(['main_sermon_id' => $sermon->id, 'absorbed_sermon_ids' => [], 'linked_section_sermon_ids' => [$update->id]]);

        $created = app(SermonCreationService::class)->createSermon($run, $this->creationOptions($run));

        $this->assertSame($sermon->id, $created->id);
        $this->assertSame(2, Sermon::query()->count());
        $this->assertSame('sermons/audio/recut.mp3', $sermon->fresh()?->audio_file_path);
        $this->assertNotSame('sermons/audio/recut.mp3', $update->fresh()?->audio_file_path);
    }

    #[Test]
    public function a_talk_section_takes_the_linked_row_and_its_type(): void
    {
        $update = $this->sermon('Barnabas Fund update');
        $sermon = $this->sermon('The Lord my shepherd');
        $run = $this->boundRun(['main_sermon_id' => $sermon->id, 'absorbed_sermon_ids' => [], 'linked_section_sermon_ids' => [$update->id]]);
        $section = ServiceSection::factory()->create(['media_processing_log_id' => $run->id]);

        $talk = app(SermonCreationService::class)->createSermon($run, $this->creationOptions($run, TalkType::PartnerUpdate, $section));

        $this->assertSame($update->id, $talk->id);
        $this->assertSame(TalkType::PartnerUpdate, $update->fresh()?->content_type);
        $this->assertSame(2, Sermon::query()->count());
    }

    #[Test]
    public function a_binding_to_a_row_of_another_occasion_is_refused(): void
    {
        $elsewhere = Sermon::factory()->create(['date' => '2005-11-27', 'service' => SermonService::Evening, 'content_type' => TalkType::Sermon]);
        $this->sermon('The Lord my shepherd');
        $run = $this->boundRun(['main_sermon_id' => $elsewhere->id, 'absorbed_sermon_ids' => [], 'linked_section_sermon_ids' => []]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('bound to sermon');

        app(SermonCreationService::class)->createSermon($run, $this->creationOptions($run));
    }

    #[Test]
    public function a_run_without_a_binding_still_finds_the_occasion_s_sermon(): void
    {
        $sermon = $this->sermon('The Lord my shepherd');
        $run = $this->boundRun(null);

        $this->assertSame($sermon->id, app(SermonCreationService::class)->createSermon($run, $this->creationOptions($run))->id);
    }

    private function sermon(string $title): Sermon
    {
        return Sermon::factory()->create([
            'date' => '2005-11-20',
            'service' => SermonService::Evening,
            'content_type' => TalkType::Sermon,
            'title' => $title,
            'livestream_processing_id' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $binding
     */
    private function boundRun(?array $binding): MediaProcessingLog
    {
        return MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2005-11-20',
            'extracted_service' => SermonService::Evening,
            'audio_file_path' => 'sermons/audio/recut.mp3',
            'processing_metadata' => $binding === null ? [] : ['sermon_binding' => $binding],
        ]);
    }

    private function creationOptions(MediaProcessingLog $run, TalkType $type = TalkType::Sermon, ?ServiceSection $section = null): SermonCreationOptions
    {
        return new SermonCreationOptions(
            audioFilePath: 'sermons/audio/recut.mp3',
            originalFilename: 'service.mp3',
            sourceType: SermonSourceType::AudioService,
            livestreamProcessingId: $run->processing_id,
            contentType: $type,
            titleStrategy: TitleGenerationStrategy::Custom,
            service: SermonService::Evening,
            date: '2005-11-20',
            customTitle: 'Recut',
            publishingSection: $section,
        );
    }
}
