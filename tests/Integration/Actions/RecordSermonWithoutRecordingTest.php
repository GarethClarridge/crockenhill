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

    /**
     * Review finding 15 (2026-11-23): the lookup took the occasion's first sermon, so on a paired tape the record
     * could land on either row. A second candidate is now never guessed between; the caller names the survivor.
     */
    #[Test]
    public function two_sermons_for_the_occasion_are_not_guessed_between(): void
    {
        $this->sermonWithoutMedia('Side A');
        $this->sermonWithoutMedia('Side B');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('name the surviving sermon');

        $this->record(NoRecordingReason::NeverRecorded, []);
    }

    #[Test]
    public function the_named_surviving_sermon_is_the_one_kept(): void
    {
        $first = $this->sermonWithoutMedia('Side A');
        $survivor = $this->sermonWithoutMedia('Side B');

        $sermon = app(RecordSermonWithoutRecording::class)(CarbonImmutable::parse('2007-05-06'), SermonService::Morning, NoRecordingReason::NeverRecorded, [], sermonId: $survivor->id);

        $this->assertTrue($survivor->is($sermon));
        $this->assertTrue($survivor->fresh()->hasNoRecording());
        $this->assertFalse($first->fresh()->hasNoRecording());
    }

    #[Test]
    public function a_named_sermon_from_another_occasion_is_refused(): void
    {
        $elsewhere = Sermon::factory()->create(['date' => '2007-05-13', 'service' => SermonService::Morning, 'content_type' => TalkType::Sermon, 'audio_file_path' => null]);

        $this->expectException(\RuntimeException::class);

        app(RecordSermonWithoutRecording::class)(CarbonImmutable::parse('2007-05-06'), SermonService::Morning, NoRecordingReason::NeverRecorded, [], sermonId: $elsewhere->id);
    }

    #[Test]
    public function a_recording_the_operator_confirmed_unplayable_is_withdrawn_and_its_path_kept_as_provenance(): void
    {
        $sermon = Sermon::factory()->create([
            'date' => '2007-05-06', 'service' => SermonService::Morning, 'content_type' => TalkType::Sermon,
            'audio_file_path' => 'sermons/gone.mp3', 'publication_state' => SermonPublicationState::Published,
        ]);

        $confirmation = ['by_user_id' => 3, 'evidence' => 'absent from public', 'assets' => RecordSermonWithoutRecording::recordingAssets($sermon)];
        $kept = app(RecordSermonWithoutRecording::class)(CarbonImmutable::parse('2007-05-06'), SermonService::Morning, NoRecordingReason::MissingFile, [],
            sermonId: $sermon->id, confirmedUnplayable: $confirmation);

        $this->assertTrue($sermon->is($kept));
        $sermon->refresh();
        $this->assertTrue($sermon->hasNoRecording());
        $this->assertNull($sermon->audio_file_path);
        $this->assertSame('sermons/gone.mp3', $sermon->recording_metadata['no_recording']['previous_audio_file_path']);
        $this->assertEquals($confirmation, $sermon->recording_metadata['no_recording']['confirmed']);
        $this->assertSame(SermonPublicationState::Published, $sermon->publication_state, 'an existing sermon keeps its publication');
    }

    #[Test]
    public function a_replacement_made_after_the_check_is_preserved(): void
    {
        $sermon = Sermon::factory()->create([
            'date' => '2007-05-06', 'service' => SermonService::Morning, 'content_type' => TalkType::Sermon,
            'asset_disk' => 'public', 'audio_file_path' => 'sermons/audio.mp3', 'video_file_path' => 'sermons/old.mp4',
        ]);
        $sermon->update(['video_file_path' => 'sermons/replacement.mp4']);

        try {
            app(RecordSermonWithoutRecording::class)(CarbonImmutable::parse('2007-05-06'), SermonService::Morning, NoRecordingReason::WrongRecording, [],
                sermonId: $sermon->id, confirmedUnplayable: ['evidence' => 'Reviewed the previous cut', 'assets' => [
                    'disk' => 'public', 'audio' => 'sermons/audio.mp3', 'video' => 'sermons/old.mp4',
                ]]);
            $this->fail('Stale evidence was accepted.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('recording changed', $exception->getMessage());
        }

        $this->assertSame('sermons/replacement.mp4', $sermon->fresh()->video_file_path);
        $this->assertFalse($sermon->fresh()->hasNoRecording());
    }

    private function sermonWithoutMedia(string $title): Sermon
    {
        return Sermon::factory()->create([
            'date' => '2007-05-06', 'service' => SermonService::Morning, 'content_type' => TalkType::Sermon,
            'audio_file_path' => null, 'title' => $title,
        ]);
    }

    /** @param array<string, array{value: string, source: string}> $facts */
    private function record(NoRecordingReason $reason, array $facts): ?Sermon
    {
        return app(RecordSermonWithoutRecording::class)(CarbonImmutable::parse('2007-05-06'), SermonService::Morning, $reason, $facts);
    }
}
