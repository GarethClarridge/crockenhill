<?php

declare(strict_types=1);

namespace Tests\Integration\Jobs;

use App\Enums\PreacherSource;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Jobs\RecheckUnresolvedTalkSpeakers;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\SpeakerEmbedding;
use App\Services\Preacher\SpeakerNamingRule;
use App\Support\MediaAssetPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SeedsSpeakerVoices;
use Tests\TestCase;

class RecheckUnresolvedTalkSpeakersTest extends TestCase
{
    use RefreshDatabase;
    use SeedsSpeakerVoices;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'media-processing.speaker_identification.enabled' => true,
            'media-processing.speaker_identification.mode' => 'enforce',
        ]);
        Storage::fake(MediaAssetPath::disk())->put('sections/talk.mp3', 'audio');
    }

    #[Test]
    public function a_new_manual_reference_rechecks_an_unanswered_talk_once_and_preserves_other_holds(): void
    {
        $subject = $this->talk();
        $rule = $this->partialMock(SpeakerNamingRule::class);
        $rule->shouldReceive('decide')->twice()->passthru();

        RecheckUnresolvedTalkSpeakers::dispatchSync();
        RecheckUnresolvedTalkSpeakers::dispatchSync();
        $this->assertNull($subject->fresh()->reviewedTalkSpeaker());

        $speaker = Preacher::factory()->create();
        $reference = $this->talk(['talk_speaker' => ['reviewed' => [
            'preacher_id' => $speaker->id,
            'preacher_name' => $speaker->name,
            'source' => PreacherSource::Manual->value,
            'review_mode' => 'manual',
        ]]]);
        $before = $reference->getRawOriginal();
        RecheckUnresolvedTalkSpeakers::dispatchSync();
        RecheckUnresolvedTalkSpeakers::dispatchSync();

        $subject->refresh();
        $this->assertSame($speaker->id, $subject->reviewedTalkSpeaker()['preacher_id'] ?? null);
        $this->assertSame(['structure_low_confidence'], $subject->metadata?->reviewFlags);
        $this->assertTrue($subject->needs_manual_review);
        $this->assertSame($before, $reference->fresh()->getRawOriginal());
    }

    #[Test]
    public function withheld_and_published_talks_are_left_alone_even_with_a_strong_match(): void
    {
        $this->commonSpeaker(Preacher::factory()->create());
        $withheld = $this->talk(['talk_type' => ['reviewed' => ['value' => 'none', 'source' => 'automatic', 'rule' => 'T11']]]);
        $published = $this->talk();
        $published->update([
            'published_sermon_id' => Sermon::factory()->create()->id,
            'publication_status' => ServiceSectionPublicationStatus::Published,
            'extracted_video_path' => 'sections/talk.mp4',
            'extracted_at' => now(),
            'published_at' => now(),
        ]);

        RecheckUnresolvedTalkSpeakers::dispatchSync();

        $this->assertNull($withheld->fresh()->reviewedTalkSpeaker());
        $this->assertNull($published->fresh()->reviewedTalkSpeaker());
    }

    #[Test]
    public function enforcement_requires_current_audio_and_an_unambiguous_voice(): void
    {
        $subject = $this->talk();
        $this->commonSpeaker(Preacher::factory()->create());
        config(['media-processing.speaker_identification.mode' => 'shadow']);
        RecheckUnresolvedTalkSpeakers::dispatchSync();
        $this->assertNull($subject->fresh()->reviewedTalkSpeaker());

        config(['media-processing.speaker_identification.mode' => 'enforce']);
        Storage::disk(MediaAssetPath::disk())->put('sections/talk.mp3', 'different');
        RecheckUnresolvedTalkSpeakers::dispatchSync();
        $this->assertNull($subject->fresh()->reviewedTalkSpeaker());

        Storage::disk(MediaAssetPath::disk())->put('sections/talk.mp3', 'audio');
        $this->commonSpeaker(Preacher::factory()->create());
        RecheckUnresolvedTalkSpeakers::dispatchSync();
        $this->assertNull($subject->fresh()->reviewedTalkSpeaker());
        $this->assertContains('talk_speaker_review', $subject->fresh()->metadata->reviewFlags);
    }

    /** @param array<string, mixed> $metadata */
    private function talk(array $metadata = []): ServiceSection
    {
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => MediaProcessingLog::factory()->livestream(),
            'section_type' => ServiceSectionType::ShortTalk,
            'extracted_audio_path' => 'sections/talk.mp3',
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => ['structure_low_confidence', 'talk_speaker_review'], ...$metadata],
        ]);
        SpeakerEmbedding::factory()->create([
            'sermon_id' => null,
            'service_section_id' => $section->id,
            'audio_sha256' => hash('sha256', 'audio'),
            'embedding' => [1.0, 0.0],
        ]);

        return $section->refresh();
    }
}
