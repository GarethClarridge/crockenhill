<?php

declare(strict_types=1);

namespace Tests\Integration\Services\SectionPublication;

use App\Data\ChurchServiceTranscript;
use App\Data\ServiceSectionMetadata;
use App\Enums\AudioProfile;
use App\Enums\SermonPublicationState;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\ChurchService\SectionPublication\TalkPublicationHandler;
use App\Services\ChurchService\SectionPublication\TalkReplacementApproval;
use App\Services\Media\Audio\ServiceTranscriptReader;
use App\Support\PublicationCandidate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\PublicationCandidateFixture;
use Tests\TestCase;

final class TalkReplacementApprovalTest extends TestCase
{
    use DatabaseTransactions;

    private ServiceSection $talk;

    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['media-processing.section_publishing.handlers' => ['short_talk' => TalkPublicationHandler::class]]);
        $run = MediaProcessingLog::factory()->livestream()->create(['file_hash' => str_repeat('a', 64)]);
        $metadata = [
            'talk_speaker' => ['reviewed' => ['preacher_name' => 'Speaker', 'source' => 'manual']],
            'talk_type' => ['reviewed' => ['value' => 'childrens_talk']],
        ];
        $talk = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk,
            'publication_status' => ServiceSectionPublicationStatus::Published,
            'published_sermon_id' => Sermon::factory(),
            'start_time' => 10, 'end_time' => 30,
            'confidence' => 0.99, 'needs_manual_review' => false,
            'asset_disk' => 'public', 'extracted_audio_path' => 'new.mp3', 'extracted_video_path' => 'new.mp4',
            'metadata' => $metadata,
        ])->refresh();
        $cut = static fn (): array => [
            ...PublicationCandidateFixture::current(AudioProfile::Speech),
            'processing_id' => $run->processing_id,
            'source_file_hash' => $run->stagedSourceFileHash(),
            'media_signature' => $talk->mediaSignature(),
            'segments' => [['start_time' => 10, 'end_time' => $talk->end_time]],
        ];
        $metadata['publication'] = ['approved_signature' => $talk->classificationSignature()];
        $metadata['moved_from'] = [
            'start_time' => 10, 'end_time' => 30,
            'published_sermon_id' => $talk->published_sermon_id,
            'classification' => $talk->classificationSignaturePayload(),
            'publication' => $metadata['publication'],
            'extraction' => $cut(),
        ];
        $talk->end_time = 31;
        $talk->duration = 21;
        $metadata['publication_candidate_extraction'] = $cut();
        $talk->update(['metadata' => $metadata]);
        Storage::disk('public')->put('new.mp3', 'audio');
        Storage::disk('public')->put('new.mp4', 'video');
        $this->talk = PublicationCandidateFixture::recordDigests($talk);
        $this->id = (string) PublicationCandidate::id($this->talk);
        $reader = $this->createStub(ServiceTranscriptReader::class);
        $reader->method('tryRead')->willReturn(new ChurchServiceTranscript([['start' => 10.0, 'end' => 29.0, 'text' => 'Talk']], 60.0, 'sidecar'));
        $this->instance(ServiceTranscriptReader::class, $reader);
    }

    #[Test]
    #[TestWith(['silent', null])]
    #[TestWith(['missing', 'uncertain_speech'])]
    #[TestWith(['word', 'speech_changed'])]
    public function it_rechecks_current_evidence_without_changing_approval(string $evidence, ?string $expected): void
    {
        $timings = $this->createMock(OutputEdgeWordTimings::class);
        $words = $evidence === 'word' ? [['start' => 29.8, 'end' => 30.1, 'word' => 'Amen']] : [];
        $timings->expects($this->once())->method('bankedWindows')->willReturn($evidence === 'missing' ? [] : [
            ['start' => 29.0, 'end' => 32.0, 'words' => $words],
        ]);
        $this->instance(OutputEdgeWordTimings::class, $timings);
        $approved = $this->talk->metadata->publication->approvedSignature;
        $this->assertNotSame($approved, $this->talk->classificationSignature());
        $this->assertSame($expected, app(TalkReplacementApproval::class)->reasonToWithhold($this->talk, $this->id));
        $this->assertFalse($this->talk->isDirty());
        $this->assertSame($approved, $this->talk->refresh()->metadata->publication->approvedSignature);
    }

    #[Test]
    #[TestWith(['talk_type.reviewed.series', 'New series', 'classification_changed'])]
    #[TestWith(['talk_speaker.reviewed.preacher_name', 'Changed', 'classification_changed'])]
    #[TestWith(['publication.approved_signature', null, 'approval_unverified'])]
    #[TestWith(['moved_from.extraction.source_file_hash', null, 'media_changed'])]
    #[TestWith(['moved_from.extraction.audio_treatment.settings', [], 'media_changed'])]
    #[TestWith(['publication_candidate_extraction.media_signature', 'stale', 'media_changed'])]
    #[TestWith(['moved_from.published_sermon_id', null, 'release_unverified'])]
    public function changed_facts_block_carry_forward(string $path, mixed $value, string $reason): void
    {
        $metadata = $this->talk->metadata->toArray();
        data_set($metadata, $path, $value);
        $this->talk->metadata = ServiceSectionMetadata::fromArray($metadata);
        $this->assertSame($reason, app(TalkReplacementApproval::class)->reasonToWithhold($this->talk, $this->id));
    }

    #[Test]
    public function a_redraw_cannot_carry_approval_to_another_title_or_item(): void
    {
        $approval = app(TalkReplacementApproval::class);
        $renamed = clone $this->talk;
        $renamed->title = 'A different title';
        $this->assertSame('classification_changed', $approval->reasonToWithhold($renamed, $this->id));

        $this->talk->church_service_item_id = ($this->talk->church_service_item_id ?? 0) + 1;
        $this->assertSame('classification_changed', $approval->reasonToWithhold($this->talk, $this->id));
    }

    #[Test]
    public function candidate_identity_holds_bytes_and_quarantine_remain_binding(): void
    {
        $approval = app(TalkReplacementApproval::class);
        $this->assertSame('candidate_unverified', $approval->reasonToWithhold($this->talk, 'old'));
        $this->talk->needs_manual_review = true;
        $this->assertSame('the section has been held for manual review', $approval->reasonToWithhold($this->talk, $this->id));
        $this->talk->needs_manual_review = false;
        Storage::disk('public')->put('new.mp3', 'other');
        $this->assertSame('candidate_bytes_unverified', $approval->reasonToWithhold($this->talk, $this->id));
        $this->talk->publishedSermon->publication_state = SermonPublicationState::Quarantined;
        $this->assertSame('release_unverified', $approval->reasonToWithhold($this->talk, $this->id));
    }
}
