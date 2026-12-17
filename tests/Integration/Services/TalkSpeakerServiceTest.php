<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Actions\HoldSectionForContentReview;
use App\Data\SpeakerEmbeddingResult;
use App\Enums\PreacherSource;
use App\Enums\ServiceSectionType;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Models\SpeakerEmbedding;
use App\Models\SpeakerNameExtraction;
use App\Models\SpeakerNameMention;
use App\Services\Preacher\EcapaSpeakerIdentificationService;
use App\Services\Preacher\TalkSpeakerService;
use App\Support\MediaAssetPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SeedsSpeakerVoices;
use Tests\TestCase;

class TalkSpeakerServiceTest extends TestCase
{
    use RefreshDatabase;
    use SeedsSpeakerVoices;

    /**
     * Put a real file behind a section's audio path.
     *
     * `predictionPayload()` checks the media disk before spawning the extractor, so a
     * section whose path points at nothing now resolves to `missing_audio` and never
     * reaches `identify()`. Any test that expects a verdict has to stage the file.
     */
    private function stageSectionAudio(string $path = 'sections/talk.mp3'): string
    {
        Storage::fake(MediaAssetPath::disk());
        Storage::disk(MediaAssetPath::disk())->put($path, 'audio');

        return $path;
    }

    private function encoderMustNotRun(): void
    {
        $encoder = $this->createMock(EcapaSpeakerIdentificationService::class);
        $encoder->expects($this->never())->method('extractEmbedding');
        $this->instance(EcapaSpeakerIdentificationService::class, $encoder);
    }

    // ── detectAndStore ────────────────────────────────────────────────────────

    #[Test]
    public function dispositioning_a_speaker_question_recomputes_review_using_current_policy(): void
    {
        $this->encoderMustNotRun();

        foreach ([
            [['structure_oos_cross_type_inversion'], false],
            [['structure_low_confidence'], true],
            [[HoldSectionForContentReview::FLAG], true],
        ] as [$flags, $expected]) {
            $section = ServiceSection::factory()->create([
                'section_type' => ServiceSectionType::ShortTalk,
                'extracted_audio_path' => null,
                'needs_manual_review' => true,
                'metadata' => ['review_flags' => [...$flags, 'talk_speaker_review']],
            ]);

            app(TalkSpeakerService::class)->detectAndStore($section);
            $section->save();

            $this->assertSame($expected, $section->fresh()->needs_manual_review);
            $this->assertSame($flags, $section->fresh()->metadata->reviewFlags);
        }
    }

    #[Test]
    public function it_does_nothing_when_section_type_is_not_childrens_talk(): void
    {
        $this->encoderMustNotRun();

        $this->app->forgetInstance(TalkSpeakerService::class);

        $log = MediaProcessingLog::factory()->livestream()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
        ]);

        app(TalkSpeakerService::class)->detectAndStore($section);
        $section->save();

        $this->assertFalse($section->fresh()->needs_manual_review);
    }

    #[Test]
    public function it_skips_identification_when_speaker_identification_is_disabled(): void
    {
        Log::spy();
        config([
            'media-processing.speaker_identification.enabled' => false,
            'media-processing.speaker_identification.provider' => 'null',
        ]);

        $this->encoderMustNotRun();

        $this->app->forgetInstance(TalkSpeakerService::class);

        $log = MediaProcessingLog::factory()->livestream()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'extracted_audio_path' => 'sections/talk.mp3',
            'duration' => 120,
            'metadata' => ['confidence_level' => 'high', 'classification_mode' => 'audio_only'],
        ]);

        app(TalkSpeakerService::class)->detectAndStore($section);
        $section->save();

        $fresh = $section->fresh();
        $this->assertFalse($fresh->needs_manual_review);
        $this->assertSame('skipped', $fresh->metadata?->toArray()['talk_speaker']['predicted']['outcome'] ?? null);
        Log::shouldHaveReceived('info')->with(
            'Children\'s talk speaker identification completed',
            \Mockery::on(fn (array $context): bool => $context['outcome'] === 'skipped'
                && $context['auto_accepted'] === false
                && $context['review_required'] === false),
        );
    }

    #[Test]
    public function it_dispositions_rather_than_reviews_when_the_audio_path_is_absent(): void
    {
        $this->encoderMustNotRun();

        $this->app->forgetInstance(TalkSpeakerService::class);

        $log = MediaProcessingLog::factory()->livestream()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'extracted_audio_path' => null,
            'metadata' => ['confidence_level' => 'high', 'classification_mode' => 'audio_only'],
        ]);

        app(TalkSpeakerService::class)->detectAndStore($section);
        $section->save();

        $fresh = $section->fresh();
        $this->assertFalse($fresh->needs_manual_review);
        $this->assertSame('missing_audio', $fresh->metadata?->toArray()['talk_speaker']['predicted']['outcome'] ?? null);
    }

    /**
     * Shadow mode proposes; it never names. A reviewed speaker is what lets a typed talk
     * publish without approval (G14, P8), so a shadow match written as `reviewed` would
     * release talks on an unmeasured voice score.
     */
    #[Test]
    public function shadow_mode_records_a_match_as_a_proposal_without_naming_the_speaker(): void
    {
        config([
            'media-processing.speaker_identification.enabled' => true,
            'media-processing.speaker_identification.mode' => 'shadow',
            'media-processing.speaker_identification.min_duration' => 30,
            'media-processing.speaker_identification.provider' => 'null',
        ]);

        $preacher = Preacher::factory()->create(['name' => 'Shadow Talk Speaker']);
        $this->commonSpeaker($preacher);
        $this->sectionVoice([0.99, 0.141]);

        $this->stageSectionAudio();
        $this->app->forgetInstance(TalkSpeakerService::class);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => MediaProcessingLog::factory()->livestream()->create()->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'extracted_audio_path' => 'sections/talk.mp3',
            'duration' => 120,
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'llm_structure',
                'review_reason' => 'talk_speaker_no_match',
                'review_flags' => ['talk_speaker_review'],
            ],
        ]);

        app(TalkSpeakerService::class)->detectAndStore($section);
        $section->save();

        $fresh = $section->fresh();
        $speakerData = $fresh->metadata?->toArray()['talk_speaker'] ?? [];

        $this->assertSame('matched', $speakerData['predicted']['outcome'] ?? null);
        $this->assertSame($preacher->id, $speakerData['predicted']['preacher_id'] ?? null);
        $this->assertArrayNotHasKey('reviewed', $speakerData);
        $this->assertFalse($fresh->hasResolvedTalkSpeaker());
        $this->assertTrue($fresh->needs_manual_review);
        $this->assertSame(['talk_speaker_review'], $fresh->metadata->reviewFlags);
        $this->assertSame('talk_speaker_no_match', $fresh->metadata?->toArray()['review_reason'] ?? null);
    }

    #[Test]
    public function shadow_mode_does_not_open_a_speaker_question_on_a_decline(): void
    {
        config([
            'media-processing.speaker_identification.enabled' => true,
            'media-processing.speaker_identification.mode' => 'shadow',
            'media-processing.speaker_identification.min_duration' => 30,
            'media-processing.speaker_identification.provider' => 'null',
        ]);

        $this->commonSpeaker(Preacher::factory()->create());
        $this->sectionVoice([0.0, 1.0]);

        $this->stageSectionAudio();
        $this->app->forgetInstance(TalkSpeakerService::class);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => MediaProcessingLog::factory()->livestream()->create()->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'extracted_audio_path' => 'sections/talk.mp3',
            'duration' => 120,
            'needs_manual_review' => false,
            'metadata' => ['classification_mode' => 'llm_structure'],
        ]);

        app(TalkSpeakerService::class)->detectAndStore($section);
        $section->save();

        $fresh = $section->fresh();

        $this->assertSame('no_match', $fresh->predictedTalkSpeaker()['outcome'] ?? null);
        $this->assertFalse($fresh->needs_manual_review);
        $this->assertSame([], $fresh->metadata->reviewFlags);
        $this->assertArrayNotHasKey('review_reason', $fresh->metadata?->toArray() ?? []);
    }

    #[Test]
    public function it_auto_accepts_a_matched_speaker_and_clears_manual_review(): void
    {
        config([
            'media-processing.speaker_identification.enabled' => true,
            'media-processing.speaker_identification.mode' => 'enforce',
            'media-processing.speaker_identification.min_duration' => 30,
            'media-processing.speaker_identification.provider' => 'null',
        ]);

        $preacher = Preacher::factory()->create(['name' => 'Jane Smith']);

        $this->commonSpeaker($preacher);
        $this->sectionVoice([0.99, 0.141]);

        $this->stageSectionAudio();
        $this->app->forgetInstance(TalkSpeakerService::class);

        $log = MediaProcessingLog::factory()->livestream()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'extracted_audio_path' => 'sections/talk.mp3',
            'duration' => 120,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high', 'classification_mode' => 'audio_only'],
        ]);

        app(TalkSpeakerService::class)->detectAndStore($section);
        $section->save();

        $fresh = $section->fresh();
        $this->assertFalse($fresh->needs_manual_review);

        $speakerData = $fresh->metadata?->toArray()['talk_speaker'] ?? [];
        $this->assertSame('matched', $speakerData['predicted']['outcome'] ?? null);
        $this->assertSame('auto_accepted', $speakerData['reviewed']['review_mode'] ?? null);
        $this->assertSame($preacher->id, $speakerData['reviewed']['preacher_id'] ?? null);
    }

    /**
     * Naming the speaker answers the speaker question, not whether the talk's own
     * content is acceptable, so neither naming path may withdraw a content hold.
     */
    #[Test]
    public function naming_the_speaker_keeps_an_operator_content_hold(): void
    {
        config([
            'media-processing.speaker_identification.enabled' => true,
            'media-processing.speaker_identification.mode' => 'enforce',
            'media-processing.speaker_identification.min_duration' => 30,
            'media-processing.speaker_identification.provider' => 'null',
        ]);

        $preacher = Preacher::factory()->create(['name' => 'Jane Smith']);
        $this->commonSpeaker($preacher);
        $this->sectionVoice([0.99, 0.141]);

        $this->stageSectionAudio();
        $this->app->forgetInstance(TalkSpeakerService::class);

        $log = MediaProcessingLog::factory()->livestream()->create();
        $autoAccepted = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'extracted_audio_path' => 'sections/talk.mp3',
            'duration' => 120,
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => [HoldSectionForContentReview::FLAG]],
        ]);

        app(TalkSpeakerService::class)->detectAndStore($autoAccepted);
        $autoAccepted->save();

        $this->assertTrue($autoAccepted->fresh()->needs_manual_review);

        $named = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => [HoldSectionForContentReview::FLAG, 'talk_speaker_review']],
        ]);

        app(TalkSpeakerService::class)->storeManualReview($named, $preacher->id, null, null);
        $named->save();

        $this->assertTrue($named->fresh()->needs_manual_review);
        $this->assertSame([HoldSectionForContentReview::FLAG], $named->fresh()->metadata?->reviewFlags);
    }

    /**
     * Naming the speaker answers only who spoke. A structure question on the same talk, such as
     * whether it is the whole item (4539, 12-17), must stay asked by either naming path.
     */
    #[Test]
    public function naming_the_speaker_keeps_a_structure_question(): void
    {
        config([
            'media-processing.speaker_identification.enabled' => true,
            'media-processing.speaker_identification.mode' => 'enforce',
            'media-processing.speaker_identification.min_duration' => 30,
            'media-processing.speaker_identification.provider' => 'null',
        ]);

        $preacher = Preacher::factory()->create(['name' => 'Jane Smith']);
        $this->commonSpeaker($preacher);
        $this->sectionVoice([0.99, 0.141]);

        $this->stageSectionAudio();
        $this->app->forgetInstance(TalkSpeakerService::class);

        $log = MediaProcessingLog::factory()->livestream()->create();
        $autoAccepted = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'extracted_audio_path' => 'sections/talk.mp3',
            'duration' => 120,
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => [ServiceStructureValidator::FLAG_TALK_FRAGMENT, 'talk_speaker_review']],
        ]);

        app(TalkSpeakerService::class)->detectAndStore($autoAccepted);
        $autoAccepted->save();

        $this->assertSame('auto_accepted', $autoAccepted->fresh()->metadata?->toArray()['talk_speaker']['reviewed']['review_mode'] ?? null);
        $this->assertSame([ServiceStructureValidator::FLAG_TALK_FRAGMENT], $autoAccepted->fresh()->metadata?->reviewFlags);
        $this->assertTrue($autoAccepted->fresh()->needs_manual_review);

        $named = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => [ServiceStructureValidator::FLAG_TALK_FRAGMENT, 'talk_speaker_review']],
        ]);

        app(TalkSpeakerService::class)->storeManualReview($named, $preacher->id, null, null);
        $named->save();

        $this->assertTrue($named->fresh()->needs_manual_review);
    }

    #[Test]
    public function it_flags_for_manual_review_when_no_match_is_found(): void
    {
        config([
            'media-processing.speaker_identification.enabled' => true,
            'media-processing.speaker_identification.mode' => 'enforce',
            'media-processing.speaker_identification.min_duration' => 30,
            'media-processing.speaker_identification.provider' => 'null',
        ]);

        $this->commonSpeaker(Preacher::factory()->create());
        $this->sectionVoice([0.0, 1.0]);

        $this->stageSectionAudio();
        $this->app->forgetInstance(TalkSpeakerService::class);

        $log = MediaProcessingLog::factory()->livestream()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'extracted_audio_path' => 'sections/talk.mp3',
            'duration' => 120,
            'metadata' => ['confidence_level' => 'high', 'classification_mode' => 'audio_only'],
        ]);

        app(TalkSpeakerService::class)->detectAndStore($section);
        $section->save();

        $fresh = $section->fresh();
        $this->assertTrue($fresh->needs_manual_review);
        $this->assertContains('talk_speaker_review', $fresh->metadata?->toArray()['review_flags'] ?? []);
    }

    /** A talk answered "not a talk" publishes nothing, so re-detection never asks who gave it. */
    #[Test]
    public function re_detection_does_not_reopen_the_speaker_question_on_a_withheld_talk(): void
    {
        config([
            'media-processing.speaker_identification.enabled' => true,
            'media-processing.speaker_identification.mode' => 'enforce',
            'media-processing.speaker_identification.min_duration' => 30,
            'media-processing.speaker_identification.provider' => 'null',
        ]);
        $this->encoderMustNotRun();
        $this->stageSectionAudio();
        $this->app->forgetInstance(TalkSpeakerService::class);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => MediaProcessingLog::factory()->livestream()->create()->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'extracted_audio_path' => 'sections/talk.mp3',
            'duration' => 120,
            'needs_manual_review' => true,
            'metadata' => [
                'review_flags' => ['talk_speaker_review'],
                'review_reason' => 'talk_speaker_no_match',
                'talk_speaker' => ['predicted' => ['outcome' => 'no_match']],
                'talk_type' => ['proposed' => null, 'reviewed' => ['value' => 'none', 'source' => 'automatic', 'rule' => 'T11']],
            ],
        ]);

        app(TalkSpeakerService::class)->detectAndStore($section);
        $section->save();

        $fresh = $section->fresh();
        $this->assertFalse($fresh->needs_manual_review);
        $this->assertSame([], $fresh->metadata->reviewFlags);
        $this->assertSame('no_match', $fresh->metadata->toArray()['talk_speaker']['predicted']['outcome'], 'the earlier prediction is kept');
    }

    #[Test]
    public function it_waits_for_a_person_when_no_voice_and_no_written_name_can_name_the_speaker(): void
    {
        config([
            'media-processing.speaker_identification.enabled' => true,
            'media-processing.speaker_identification.mode' => 'enforce',
        ]);

        $this->sectionVoice([0.99, 0.141]);

        $this->stageSectionAudio();
        $this->app->forgetInstance(TalkSpeakerService::class);

        $section = ServiceSection::factory()->create([
            'section_type' => ServiceSectionType::ShortTalk,
            'extracted_audio_path' => 'sections/talk.mp3',
            'duration' => 120,
            'needs_manual_review' => false,
            'metadata' => ['classification_mode' => 'llm_structure'],
        ]);

        app(TalkSpeakerService::class)->detectAndStore($section);
        $section->save();

        $fresh = $section->fresh();
        // Nothing known about anyone: the talk waits for a person rather than going unasked.
        $this->assertTrue($fresh->needs_manual_review);
        $this->assertSame('no_match', $fresh->metadata['talk_speaker']['predicted']['outcome'] ?? null);
        $this->assertContains('talk_speaker_review', $fresh->metadata['review_flags'] ?? []);
    }

    #[Test]
    public function it_withdraws_review_for_a_short_talk_even_when_a_voice_library_exists(): void
    {
        config([
            'media-processing.speaker_identification.enabled' => true,
            'media-processing.speaker_identification.mode' => 'enforce',
            'media-processing.speaker_identification.min_duration' => 30,
            'media-processing.speaker_identification.provider' => 'null',
        ]);

        // The library is the point: before 2026-09-03 an eligible library sent every
        // non-matching outcome down the review branch, so a 12-second talk opened a
        // question about audio too short to answer it.

        $this->encoderMustNotRun();

        $this->stageSectionAudio();
        $this->app->forgetInstance(TalkSpeakerService::class);

        $log = MediaProcessingLog::factory()->livestream()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'extracted_audio_path' => 'sections/talk.mp3',
            // ServiceSectionFactory recomputes `duration` from the timestamps, so setting
            // `duration` alone is silently discarded.
            'start_time' => 0,
            'end_time' => 12,
            'metadata' => ['classification_mode' => 'llm_structure'],
        ]);

        app(TalkSpeakerService::class)->detectAndStore($section);
        $section->save();

        $fresh = $section->fresh();
        $this->assertFalse($fresh->needs_manual_review);
        $this->assertSame('short_audio', $fresh->metadata?->toArray()['talk_speaker']['predicted']['outcome'] ?? null);
        $this->assertNotContains('talk_speaker_review', $fresh->metadata?->toArray()['review_flags'] ?? []);
    }

    #[Test]
    public function it_reports_missing_audio_without_calling_the_extractor_when_the_file_has_been_reaped(): void
    {
        config([
            'media-processing.speaker_identification.enabled' => true,
            'media-processing.speaker_identification.mode' => 'enforce',
            'media-processing.speaker_identification.min_duration' => 30,
            'media-processing.speaker_identification.provider' => 'null',
        ]);

        $this->encoderMustNotRun();

        // Path recorded, file gone — the ordinary state of a published section whose audio
        // has been cleaned up while the run's full audio is retained.
        Storage::fake(MediaAssetPath::disk());

        $this->app->forgetInstance(TalkSpeakerService::class);

        $log = MediaProcessingLog::factory()->livestream()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'extracted_audio_path' => 'section-publications/671/reaped.mp3',
            'duration' => 300,
            'metadata' => ['classification_mode' => 'llm_structure'],
        ]);

        app(TalkSpeakerService::class)->detectAndStore($section);
        $section->save();

        $fresh = $section->fresh();
        $this->assertFalse($fresh->needs_manual_review);
        $this->assertSame('missing_audio', $fresh->metadata?->toArray()['talk_speaker']['predicted']['outcome'] ?? null);
    }

    #[Test]
    public function it_keeps_the_named_shortlist_when_the_voice_cannot_name_one_speaker(): void
    {
        config([
            'media-processing.speaker_identification.enabled' => true,
            'media-processing.speaker_identification.mode' => 'enforce',
            'media-processing.speaker_identification.min_duration' => 30,
            'media-processing.speaker_identification.provider' => 'null',
        ]);

        $first = Preacher::factory()->create(['name' => 'Mark Drury']);
        $second = Preacher::factory()->create(['name' => 'Laurie Everest']);
        $this->commonSpeaker($first, [1.0, 0.0], recordings: 3);
        $this->commonSpeaker($second, [0.6, 0.8], recordings: 1);
        $this->sectionVoice([0.99, 0.141]);

        $this->stageSectionAudio();
        $this->app->forgetInstance(TalkSpeakerService::class);

        $log = MediaProcessingLog::factory()->livestream()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'extracted_audio_path' => 'sections/talk.mp3',
            'duration' => 300,
            'metadata' => ['classification_mode' => 'llm_structure'],
        ]);

        app(TalkSpeakerService::class)->detectAndStore($section);
        $section->save();

        $fresh = $section->fresh();

        // The question stays open — but it is now a shortlist rather than a blank.
        $this->assertTrue($fresh->needs_manual_review);
        $candidates = $fresh->metadata?->toArray()['talk_speaker']['predicted']['candidates'] ?? [];
        $this->assertSame([$first->id, $second->id], array_column($candidates, 'preacher_id'));
        $this->assertSame(['Mark Drury', 'Laurie Everest'], array_column($candidates, 'preacher_name'));
    }

    /**
     * The fault that produced this test: the CBC media drive detached on 2026-09-03 and
     * remounted under a different name, so every exists() against `historic_staging`
     * answered false. Read as `missing_audio` that would have dispositioned each section
     * and withdrawn its review flag — retiring open questions in bulk because a volume
     * was unplugged.
     */
    #[Test]
    public function it_reports_an_error_rather_than_missing_audio_when_the_media_disk_is_detached(): void
    {
        config([
            'media-processing.speaker_identification.enabled' => true,
            'media-processing.speaker_identification.mode' => 'enforce',
            'media-processing.speaker_identification.min_duration' => 30,
            'media-processing.speaker_identification.provider' => 'null',
            'media-processing.storage.sermon_disk' => 'detached_volume',
            'filesystems.disks.detached_volume' => [
                'driver' => 'local',
                'root' => '/mnt/a-volume-that-is-not-mounted',
            ],
        ]);

        $this->encoderMustNotRun();

        $this->app->forgetInstance(TalkSpeakerService::class);

        $log = MediaProcessingLog::factory()->livestream()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'extracted_audio_path' => 'section-publications/talk.mp3',
            'start_time' => 0,
            'end_time' => 300,
            'metadata' => ['review_flags' => ['talk_speaker_review']],
        ]);

        app(TalkSpeakerService::class)->detectAndStore($section);
        $section->save();

        $fresh = $section->fresh();

        // `error` is a review-opening outcome, so the question survives the outage.
        $this->assertSame('error', $fresh->metadata?->toArray()['talk_speaker']['predicted']['outcome'] ?? null);
        $this->assertContains('talk_speaker_review', $fresh->metadata?->toArray()['review_flags'] ?? []);
        $this->assertTrue($fresh->needs_manual_review);
    }

    // ── The naming rule for talks ─────────────────────────────────────────────

    /**
     * @return array{0: ServiceSection, 1: ChurchService}
     */
    private function talkInService(string $date = '2026-11-22', string $service = 'morning'): array
    {
        $churchService = ChurchService::factory()->create(['date' => $date, 'service' => $service]);
        $item = ChurchServiceItem::factory()->create(['church_service_id' => $churchService->id]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => MediaProcessingLog::factory()->livestream()->create()->id,
            'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'extracted_audio_path' => 'sections/talk.mp3',
            'duration' => 120,
            'metadata' => ['classification_mode' => 'llm_structure'],
        ]);

        return [$section, $churchService];
    }

    private function talkMention(ChurchService $service, Preacher $preacher, string $role, ?string $on = null): void
    {
        SpeakerNameMention::factory()->create([
            'speaker_name_extraction_id' => SpeakerNameExtraction::factory()->create(['superseded_at' => null])->id,
            'target_date' => $service->date->toDateString(),
            'target_service' => $on ?? $service->service->value,
            'role' => $role,
            'spoken_name' => $preacher->name,
            'resolution' => 'full_name',
            'preacher_id' => $preacher->id,
            'candidate_preacher_ids' => [$preacher->id],
        ]);
    }

    private function enforceTalkNaming(): void
    {
        config([
            'media-processing.speaker_identification.enabled' => true,
            'media-processing.speaker_identification.mode' => 'enforce',
            'media-processing.speaker_identification.min_duration' => 30,
        ]);
        $this->stageSectionAudio();
        $this->app->forgetInstance(TalkSpeakerService::class);
    }

    #[Test]
    public function a_visitor_is_named_when_the_talks_own_written_name_and_the_voice_agree(): void
    {
        $this->enforceTalkNaming();
        $visitor = Preacher::factory()->create(['name' => 'Guy Visitor']);
        $this->commonSpeaker($visitor, [1.0, 0.0], recordings: 2);
        $this->sectionVoice([0.99, 0.141]);
        [$section, $service] = $this->talkInService();
        $this->talkMention($service, $visitor, 'childrens_talk');

        app(TalkSpeakerService::class)->detectAndStore($section);
        $section->save();

        $data = $section->fresh()->metadata->toArray()['talk_speaker'];
        $this->assertSame('matched', $data['predicted']['outcome']);
        $this->assertSame('text_and_voice', $data['predicted']['naming']['basis']);
        $this->assertSame($visitor->id, $data['reviewed']['preacher_id']);
    }

    #[Test]
    public function a_common_speakers_voice_names_the_talk_even_when_the_written_name_is_someone_else(): void
    {
        $this->enforceTalkNaming();
        $mark = Preacher::factory()->create(['name' => 'Mark Drury']);
        $laurie = Preacher::factory()->create(['name' => 'Laurie Everest']);
        $this->commonSpeaker($mark);
        $this->commonSpeaker($laurie, [0.0, 1.0], recordings: 2);
        $this->sectionVoice([0.99, 0.141]);
        [$section, $service] = $this->talkInService();
        $this->talkMention($service, $laurie, 'childrens_talk');

        app(TalkSpeakerService::class)->detectAndStore($section);

        $data = $section->metadata->toArray()['talk_speaker'];
        $this->assertSame('matched', $data['predicted']['outcome']);
        $this->assertSame('voice', $data['predicted']['naming']['basis']);
        $this->assertSame($mark->id, $data['reviewed']['preacher_id']);
    }

    #[Test]
    public function a_common_speakers_voice_names_the_talk_when_the_written_name_is_a_story_subject(): void
    {
        $this->enforceTalkNaming();
        $mark = Preacher::factory()->create(['name' => 'Mark Drury']);
        $this->commonSpeaker($mark);
        $this->sectionVoice([0.99, 0.141]);
        [$section, $service] = $this->talkInService();
        SpeakerNameMention::factory()->create([
            'speaker_name_extraction_id' => SpeakerNameExtraction::factory()->create(['superseded_at' => null])->id,
            'target_date' => $service->date->toDateString(),
            'target_service' => $service->service->value,
            'role' => 'childrens_talk',
            'spoken_name' => 'Charles Wesley',
            'resolution' => 'unresolved',
            'preacher_id' => null,
            'candidate_preacher_ids' => [],
        ]);

        app(TalkSpeakerService::class)->detectAndStore($section);

        $data = $section->metadata->toArray()['talk_speaker'];
        $this->assertSame('matched', $data['predicted']['outcome']);
        $this->assertSame($mark->id, $data['reviewed']['preacher_id']);
        $this->assertSame(['Charles Wesley'], $data['predicted']['naming']['unresolved_names']);
    }

    /**
     * A silent 16 kHz mono WAV of the given length, so the real ffmpeg cut has something to cut.
     */
    private function silentWav(int $seconds): string
    {
        $data = str_repeat("\0", 32000 * $seconds);

        return 'RIFF'.pack('V', 36 + strlen($data)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16).'data'.pack('V', strlen($data)).$data;
    }

    /**
     * A talk whose own cut is gone, in a run whose whole-service audio is kept.
     *
     * @return array{0: ServiceSection, 1: ChurchService}
     */
    private function talkInRunAudioOnly(?string $ownPath): array
    {
        Storage::fake('service_artifacts');
        Storage::disk('service_artifacts')->put('service-audio/2026-11-22/morning-run.mp3', $this->silentWav(60));

        $churchService = ChurchService::factory()->create(['date' => '2026-11-22', 'service' => 'morning']);
        $item = ChurchServiceItem::factory()->create(['church_service_id' => $churchService->id]);
        $log = MediaProcessingLog::factory()->livestream()->create(['processing_metadata' => [
            'service_artifacts' => [['kind' => 'audio', 'disk' => 'service_artifacts', 'path' => 'service-audio/2026-11-22/morning-run.mp3']],
        ]]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'extracted_audio_path' => $ownPath,
            'start_time' => 10,
            'end_time' => 50,
            'metadata' => ['classification_mode' => 'llm_structure'],
        ]);

        return [$section, $churchService];
    }

    #[Test]
    public function a_talk_whose_own_cut_is_gone_is_heard_in_its_window_of_the_run_audio(): void
    {
        $this->enforceTalkNaming();
        $mark = Preacher::factory()->create(['name' => 'Mark Drury']);
        $this->commonSpeaker($mark);

        $heard = [];
        $encoder = $this->createStub(EcapaSpeakerIdentificationService::class);
        $encoder->method('extractEmbedding')->willReturnCallback(function (string $path, ?string $disk) use (&$heard): SpeakerEmbeddingResult {
            $heard = ['disk' => $disk, 'bytes' => Storage::disk('local')->size($path)];

            return SpeakerEmbeddingResult::success([0.99, 0.141], 40.0, 5, 1.0);
        });
        $this->instance(EcapaSpeakerIdentificationService::class, $encoder);
        $this->app->forgetInstance(TalkSpeakerService::class);

        [$section] = $this->talkInRunAudioOnly('section-publications/reaped.mp3');

        app(TalkSpeakerService::class)->detectAndStore($section);

        // The encoder was given the forty-second window (10 s to 50 s) of the minute-long run audio, not the whole file.
        $this->assertSame('local', $heard['disk']);
        $this->assertEqualsWithDelta(40 * 32000, $heard['bytes'], 8000);
        $this->assertSame($mark->id, $section->metadata->toArray()['talk_speaker']['reviewed']['preacher_id'] ?? null);
        $this->assertSame(1, SpeakerEmbedding::query()->where('service_section_id', $section->id)->where('status', 'embedded')->count());
        $this->assertSame([], Storage::disk('local')->files('temp/speaker-identification'));
    }

    #[Test]
    public function a_talk_that_never_had_a_cut_is_heard_in_the_run_audio_too(): void
    {
        $this->enforceTalkNaming();
        $this->commonSpeaker(Preacher::factory()->create(['name' => 'Mark Drury']));
        $this->sectionVoice([0.99, 0.141]);
        [$section] = $this->talkInRunAudioOnly(null);

        app(TalkSpeakerService::class)->detectAndStore($section);

        $this->assertSame('matched', $section->metadata->toArray()['talk_speaker']['predicted']['outcome']);
    }

    #[Test]
    public function a_talk_with_neither_its_own_cut_nor_run_audio_is_still_missing_audio(): void
    {
        $this->enforceTalkNaming();
        $this->encoderMustNotRun();
        $this->app->forgetInstance(TalkSpeakerService::class);
        [$section] = $this->talkInRunAudioOnly(null);
        Storage::disk('service_artifacts')->delete('service-audio/2026-11-22/morning-run.mp3');

        app(TalkSpeakerService::class)->detectAndStore($section);

        $this->assertSame('missing_audio', $section->metadata->toArray()['talk_speaker']['predicted']['outcome']);
        $this->assertFalse($section->needs_manual_review);
    }

    #[Test]
    public function a_window_that_cannot_be_cut_opens_a_review_instead_of_vanishing(): void
    {
        $this->enforceTalkNaming();
        $this->commonSpeaker(Preacher::factory()->create());
        $this->encoderMustNotRun();
        $this->app->forgetInstance(TalkSpeakerService::class);
        [$section] = $this->talkInRunAudioOnly(null);
        Storage::disk('service_artifacts')->put('service-audio/2026-11-22/morning-run.mp3', 'this is not audio');

        app(TalkSpeakerService::class)->detectAndStore($section);

        $this->assertSame('error', $section->metadata->toArray()['talk_speaker']['predicted']['outcome']);
        $this->assertTrue($section->needs_manual_review);
        $this->assertSame('failed', SpeakerEmbedding::query()->where('service_section_id', $section->id)->value('status'));
        $this->assertSame([], Storage::disk('local')->files('temp/speaker-identification'));
    }

    #[Test]
    public function the_run_audio_window_is_measured_once_until_it_changes(): void
    {
        $this->enforceTalkNaming();
        $this->commonSpeaker(Preacher::factory()->create());

        $encoder = $this->createMock(EcapaSpeakerIdentificationService::class);
        $encoder->expects($this->exactly(2))->method('extractEmbedding')->willReturn(SpeakerEmbeddingResult::success([0.0, 1.0], 10.0, 5, 1.0));
        $this->instance(EcapaSpeakerIdentificationService::class, $encoder);
        $this->app->forgetInstance(TalkSpeakerService::class);
        [$section] = $this->talkInRunAudioOnly(null);

        app(TalkSpeakerService::class)->detectAndStore($section);
        app(TalkSpeakerService::class)->detectAndStore($section);
        $this->assertSame(1, SpeakerEmbedding::query()->where('service_section_id', $section->id)->count());

        // The run's audio is replaced: the stored voice no longer describes it, so it is measured again.
        Storage::disk('service_artifacts')->put('service-audio/2026-11-22/morning-run.mp3', $this->silentWav(61));
        app(TalkSpeakerService::class)->detectAndStore($section);
    }

    #[Test]
    public function a_name_written_for_the_other_service_that_day_is_not_this_talks_evidence(): void
    {
        $this->enforceTalkNaming();
        $visitor = Preacher::factory()->create(['name' => 'Guy Visitor']);
        $this->commonSpeaker($visitor, [1.0, 0.0], recordings: 2);
        $this->sectionVoice([0.99, 0.141]);
        [$section, $service] = $this->talkInService(service: 'morning');
        $this->talkMention($service, $visitor, 'childrens_talk', on: 'evening');

        app(TalkSpeakerService::class)->detectAndStore($section);

        $data = $section->metadata->toArray()['talk_speaker'];
        $this->assertNotSame('matched', $data['predicted']['outcome']);
        $this->assertArrayNotHasKey('reviewed', $data);
    }

    #[Test]
    public function a_sermon_preacher_the_same_day_may_still_be_recognised_in_a_talk(): void
    {
        $this->enforceTalkNaming();
        $mark = Preacher::factory()->create(['name' => 'Mark Drury']);
        $this->commonSpeaker($mark);
        $sameDay = Sermon::factory()->create([
            'date' => '2026-11-22', 'service' => 'morning', 'preacher_id' => $mark->id,
            'preacher' => $mark->name, 'preacher_source' => PreacherSource::Id3->value,
        ]);
        SpeakerEmbedding::factory()->create(['sermon_id' => $sameDay->id, 'embedding' => [1.0, 0.0]]);
        $this->sectionVoice([0.99, 0.141]);
        [$section] = $this->talkInService();

        app(TalkSpeakerService::class)->detectAndStore($section);

        $this->assertSame($mark->id, $section->metadata->toArray()['talk_speaker']['reviewed']['preacher_id'] ?? null);
    }

    #[Test]
    public function the_voice_is_measured_once_per_audio_file(): void
    {
        $this->enforceTalkNaming();
        $this->commonSpeaker(Preacher::factory()->create());

        $encoder = $this->createMock(EcapaSpeakerIdentificationService::class);
        $encoder->expects($this->once())->method('extractEmbedding')->willReturn(SpeakerEmbeddingResult::success([0.0, 1.0], 120.0, 5, 1.0));
        $this->instance(EcapaSpeakerIdentificationService::class, $encoder);
        $this->app->forgetInstance(TalkSpeakerService::class);
        [$section] = $this->talkInService();

        app(TalkSpeakerService::class)->detectAndStore($section);
        app(TalkSpeakerService::class)->detectAndStore($section);

        $this->assertSame(1, SpeakerEmbedding::query()->where('service_section_id', $section->id)->count());
    }

    // ── storeManualReview ─────────────────────────────────────────────────────

    #[Test]
    public function it_stores_a_manual_review_with_a_preacher_id(): void
    {
        $preacher = Preacher::factory()->create(['name' => 'Bob Jones']);

        $log = MediaProcessingLog::factory()->livestream()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'needs_manual_review' => true,
            'metadata' => [
                'confidence_level' => 'low',
                'classification_mode' => 'audio_only',
                'review_flags' => ['talk_speaker_review'],
            ],
        ]);

        $service = app(TalkSpeakerService::class);
        $service->storeManualReview($section, $preacher->id, null, 1);
        $section->save();

        $fresh = $section->fresh();
        $this->assertFalse($fresh->needs_manual_review);

        $reviewed = $fresh->metadata?->toArray()['talk_speaker']['reviewed'] ?? [];
        $this->assertSame($preacher->id, $reviewed['preacher_id']);
        $this->assertSame('manual_override', $reviewed['review_mode']);
    }

    #[Test]
    public function it_stores_a_manual_review_with_free_text_speaker_name(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'needs_manual_review' => true,
            'metadata' => ['confidence_level' => 'low', 'classification_mode' => 'audio_only'],
        ]);

        $service = app(TalkSpeakerService::class);
        $service->storeManualReview($section, null, 'Guest Speaker', 2);
        $section->save();

        $fresh = $section->fresh();
        $this->assertFalse($fresh->needs_manual_review);

        $reviewed = $fresh->metadata?->toArray()['talk_speaker']['reviewed'] ?? [];
        $this->assertSame('Guest Speaker', $reviewed['preacher_name']);
        $this->assertNull($reviewed['preacher_id']);
        $this->assertSame('manual_free_text', $reviewed['review_mode']);
    }

    #[Test]
    public function it_does_nothing_when_both_preacher_id_and_name_are_absent(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'needs_manual_review' => true,
            'metadata' => ['confidence_level' => 'low', 'classification_mode' => 'audio_only'],
        ]);

        $service = app(TalkSpeakerService::class);
        $service->storeManualReview($section, null, null, 1);
        $section->save();

        $this->assertTrue($section->fresh()->needs_manual_review);
    }

    #[Test]
    public function it_does_nothing_for_non_childrens_talk_sections_in_store_manual_review(): void
    {
        $preacher = Preacher::factory()->create();

        $log = MediaProcessingLog::factory()->livestream()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high', 'classification_mode' => 'audio_only'],
        ]);

        $service = app(TalkSpeakerService::class);
        $service->storeManualReview($section, $preacher->id, null, 1);
        $section->save();

        $this->assertFalse($section->fresh()->needs_manual_review);
    }

    #[Test]
    public function it_records_the_rank_when_a_reviewer_confirms_a_candidate_the_model_proposed(): void
    {
        $top = Preacher::factory()->create(['name' => 'Mark Drury']);
        $second = Preacher::factory()->create(['name' => 'Laurie Everest']);

        $section = ServiceSection::factory()->create([
            'section_type' => ServiceSectionType::ShortTalk->value,
            'needs_manual_review' => true,
            'metadata' => [
                'review_flags' => ['talk_speaker_review'],
                'review_reason' => 'talk_speaker_ambiguous',
                'talk_speaker' => [
                    'predicted' => [
                        'outcome' => 'ambiguous',
                        'confidence' => 0.838,
                        'candidates' => [
                            ['preacher_id' => $top->id, 'preacher_name' => 'Mark Drury', 'score' => 0.838],
                            ['preacher_id' => $second->id, 'preacher_name' => 'Laurie Everest', 'score' => 0.751],
                        ],
                    ],
                ],
            ],
        ]);

        app(TalkSpeakerService::class)->storeManualReview($section, $second->id, null, 7);
        $section->save();

        $reviewed = $section->fresh()->metadata?->toArray()['talk_speaker']['reviewed'] ?? [];

        // Rank rather than a boolean: "how often was our top candidate right?" has to be
        // answerable from stored reviews before the sub-0.10 margin band could ever be
        // auto-accepted.
        $this->assertSame('proposal_confirmed', $reviewed['review_mode'] ?? null);
        $this->assertSame(2, $reviewed['proposal_rank'] ?? null);
        $this->assertSame($second->id, $reviewed['preacher_id'] ?? null);
        $this->assertFalse($section->fresh()->needs_manual_review);
    }

    #[Test]
    public function it_records_a_manual_override_when_the_reviewer_names_someone_never_proposed(): void
    {
        $proposed = Preacher::factory()->create(['name' => 'Mark Drury']);
        $actual = Preacher::factory()->create(['name' => 'Someone Else']);

        $section = ServiceSection::factory()->create([
            'section_type' => ServiceSectionType::ShortTalk->value,
            'needs_manual_review' => true,
            'metadata' => [
                'review_flags' => ['talk_speaker_review'],
                'talk_speaker' => [
                    'predicted' => [
                        'outcome' => 'ambiguous',
                        'candidates' => [
                            ['preacher_id' => $proposed->id, 'preacher_name' => 'Mark Drury', 'score' => 0.838],
                        ],
                    ],
                ],
            ],
        ]);

        app(TalkSpeakerService::class)->storeManualReview($section, $actual->id, null, 7);
        $section->save();

        $reviewed = $section->fresh()->metadata?->toArray()['talk_speaker']['reviewed'] ?? [];

        $this->assertSame('manual_override', $reviewed['review_mode'] ?? null);
        $this->assertArrayHasKey('proposal_rank', $reviewed);
        $this->assertNull($reviewed['proposal_rank']);
    }
}
