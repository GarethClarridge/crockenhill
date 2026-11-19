<?php

declare(strict_types=1);

namespace Tests\Integration\Actions;

use App\Actions\RecordSermonWithoutRecording;
use App\Enums\NoRecordingReason;
use App\Enums\RecordingAvailability;
use App\Enums\SermonPublicationState;
use App\Enums\SermonService;
use App\Enums\TalkType;
use App\Models\Sermon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * R2 (audio-only plan §4.8): a confirmed sermon keeps its record without a usable recording.
 */
class RecordSermonWithoutRecordingTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_sermon_with_no_recording_is_kept_from_its_facts_and_quarantined(): void
    {
        $sermon = $this->record(NoRecordingReason::MissingFile, [
            'title' => ['value' => 'The Good Shepherd', 'source' => 'manifest'],
            'speaker' => ['value' => 'Pastor Example', 'source' => 'id3'],
        ]);

        $this->assertInstanceOf(Sermon::class, $sermon);
        $this->assertSame('The Good Shepherd', $sermon->title);
        $this->assertSame('Pastor Example', $sermon->preacher);
        $this->assertNull($sermon->audio_file_path);
        $this->assertSame(RecordingAvailability::NoRecording, $sermon->recording_availability);
        $this->assertSame(SermonPublicationState::Quarantined, $sermon->publication_state);
        $this->assertSame('missing_file', $sermon->recording_metadata['no_recording']['reason']);
        $this->assertSame(['title' => 'manifest', 'speaker' => 'id3'], $sermon->recording_metadata['no_recording']['fact_sources']);
    }

    #[Test]
    public function recording_it_twice_links_the_same_record(): void
    {
        $first = $this->record(NoRecordingReason::ExactSilence, ['title' => ['value' => 'Hope', 'source' => 'manifest']]);
        $second = $this->record(NoRecordingReason::ExactSilence, ['title' => ['value' => 'Hope', 'source' => 'manifest']]);

        $this->assertInstanceOf(Sermon::class, $first);
        $this->assertTrue($first->is($second));
        $this->assertSame(1, Sermon::query()->count());
    }

    #[Test]
    public function a_sermon_with_playable_media_is_never_withdrawn(): void
    {
        $playable = Sermon::factory()->create([
            'date' => '2007-05-06', 'service' => SermonService::Morning, 'content_type' => TalkType::Sermon,
            'audio_file_path' => 'sermons/playable.mp3', 'publication_state' => SermonPublicationState::Published,
        ]);

        $this->assertNull($this->record(NoRecordingReason::UnintelligibleNoise, []));

        $playable->refresh();
        $this->assertSame('sermons/playable.mp3', $playable->audio_file_path);
        $this->assertNull($playable->recording_availability);
        $this->assertSame(SermonPublicationState::Published, $playable->publication_state);
    }

    #[Test]
    public function an_existing_record_without_media_is_linked_and_marked(): void
    {
        $existing = Sermon::factory()->create([
            'date' => '2007-05-06', 'service' => SermonService::Morning, 'content_type' => TalkType::Sermon,
            'audio_file_path' => null, 'title' => 'Kept title',
        ]);

        $sermon = $this->record(NoRecordingReason::NeverRecorded, ['title' => ['value' => 'Other', 'source' => 'email']]);

        $this->assertInstanceOf(Sermon::class, $sermon);
        $this->assertTrue($existing->is($sermon));
        $this->assertSame('Kept title', $sermon->fresh()->title);
        $this->assertTrue($sermon->fresh()->hasNoRecording());
    }

    /** @param array<string, array{value: string, source: string}> $facts */
    private function record(NoRecordingReason $reason, array $facts): ?Sermon
    {
        return app(RecordSermonWithoutRecording::class)(CarbonImmutable::parse('2007-05-06'), SermonService::Morning, $reason, $facts);
    }
}
