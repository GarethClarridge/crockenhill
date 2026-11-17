<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Actions\HoldSectionForContentReview;
use App\Contracts\SpeakerIdentificationInterface;
use App\Data\SpeakerMatchResult;
use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\ServiceSection;
use App\Models\SpeakerProfile;
use App\Services\Preacher\TalkSpeakerService;
use App\Support\MediaAssetPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TalkSpeakerServiceTest extends TestCase
{
    use RefreshDatabase;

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

    // ── detectAndStore ────────────────────────────────────────────────────────

    #[Test]
    public function dispositioning_a_speaker_question_recomputes_review_using_current_policy(): void
    {
        $speaker = $this->mock(SpeakerIdentificationInterface::class);
        $speaker->shouldNotReceive('identify');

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
        $speaker = $this->mock(SpeakerIdentificationInterface::class);
        $speaker->shouldNotReceive('identify');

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

        $speaker = $this->mock(SpeakerIdentificationInterface::class);
        $speaker->shouldNotReceive('identify');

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
        $speaker = $this->mock(SpeakerIdentificationInterface::class);
        $speaker->shouldNotReceive('identify');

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
        SpeakerProfile::factory()->create(['preacher_id' => $preacher->id]);

        $speaker = $this->mock(SpeakerIdentificationInterface::class);
        $speaker->shouldReceive('identify')->once()->andReturn(new SpeakerMatchResult(
            matched: true,
            matchedPreacherId: $preacher->id,
            matchedPreacherName: $preacher->name,
            topScore: 0.92,
            secondScore: 0.45,
            margin: 0.47,
        ));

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

        SpeakerProfile::factory()->create(['preacher_id' => Preacher::factory()->create()->id]);

        $speaker = $this->mock(SpeakerIdentificationInterface::class);
        $speaker->shouldReceive('identify')->once()->andReturn(
            SpeakerMatchResult::noMatch(0.40, 0.35, [], 'Score below threshold')
        );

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

        // A SpeakerProfile must exist so eligibleProfiles() returns a non-empty collection
        SpeakerProfile::factory()->create(['preacher_id' => $preacher->id]);

        $matchResult = new SpeakerMatchResult(
            matched: true,
            matchedPreacherId: $preacher->id,
            matchedPreacherName: $preacher->name,
            topScore: 0.92,
            secondScore: 0.45,
            margin: 0.47,
        );

        $speaker = $this->mock(SpeakerIdentificationInterface::class);
        $speaker->shouldReceive('identify')->once()->andReturn($matchResult);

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
        SpeakerProfile::factory()->create(['preacher_id' => $preacher->id]);

        $speaker = $this->mock(SpeakerIdentificationInterface::class);
        $speaker->shouldReceive('identify')->once()->andReturn(new SpeakerMatchResult(
            matched: true,
            matchedPreacherId: $preacher->id,
            matchedPreacherName: $preacher->name,
            topScore: 0.92,
            secondScore: 0.45,
            margin: 0.47,
        ));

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

    #[Test]
    public function it_flags_for_manual_review_when_no_match_is_found(): void
    {
        config([
            'media-processing.speaker_identification.enabled' => true,
            'media-processing.speaker_identification.mode' => 'enforce',
            'media-processing.speaker_identification.min_duration' => 30,
            'media-processing.speaker_identification.provider' => 'null',
        ]);

        // A SpeakerProfile must exist so eligibleProfiles() returns a non-empty collection
        SpeakerProfile::factory()->create();

        $speaker = $this->mock(SpeakerIdentificationInterface::class);
        $speaker->shouldReceive('identify')->once()->andReturn(SpeakerMatchResult::noMatch(topScore: 0.4));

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

    #[Test]
    public function it_keeps_a_prediction_without_opening_review_when_no_compatible_profile_exists(): void
    {
        config([
            'media-processing.speaker_identification.enabled' => true,
            'media-processing.speaker_identification.mode' => 'enforce',
            'media-processing.speaker_identification.provider' => 'resemblyzer',
            'media-processing.speaker_identification.model_version' => 'v1.0',
        ]);

        $speaker = $this->mock(SpeakerIdentificationInterface::class);
        $speaker->shouldNotReceive('identify');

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
        $this->assertFalse($fresh->needs_manual_review);
        $this->assertSame('no_profiles', $fresh->metadata['talk_speaker']['predicted']['outcome'] ?? null);
        $this->assertNotContains('talk_speaker_review', $fresh->metadata['review_flags'] ?? []);
    }

    #[Test]
    public function it_withdraws_review_for_a_short_talk_even_when_profiles_exist(): void
    {
        config([
            'media-processing.speaker_identification.enabled' => true,
            'media-processing.speaker_identification.mode' => 'enforce',
            'media-processing.speaker_identification.min_duration' => 30,
            'media-processing.speaker_identification.provider' => 'null',
        ]);

        // The profile is the point: before 2026-09-03 an eligible profile sent every
        // non-matching outcome down the review branch, so a 12-second talk opened a
        // question about audio too short to answer it.
        SpeakerProfile::factory()->create();

        $speaker = $this->mock(SpeakerIdentificationInterface::class);
        $speaker->shouldNotReceive('identify');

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

        SpeakerProfile::factory()->create();

        $speaker = $this->mock(SpeakerIdentificationInterface::class);
        $speaker->shouldNotReceive('identify');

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
    public function it_keeps_the_named_shortlist_when_the_model_cannot_separate_the_candidates(): void
    {
        config([
            'media-processing.speaker_identification.enabled' => true,
            'media-processing.speaker_identification.mode' => 'enforce',
            'media-processing.speaker_identification.min_duration' => 30,
            'media-processing.speaker_identification.provider' => 'null',
        ]);

        $first = Preacher::factory()->create(['name' => 'Mark Drury']);
        $second = Preacher::factory()->create(['name' => 'Laurie Everest']);
        SpeakerProfile::factory()->create(['preacher_id' => $first->id]);

        $candidates = [
            ['preacher_id' => $first->id, 'preacher_name' => 'Mark Drury', 'score' => 0.838],
            ['preacher_id' => $second->id, 'preacher_name' => 'Laurie Everest', 'score' => 0.751],
        ];

        $speaker = $this->mock(SpeakerIdentificationInterface::class);
        $speaker->shouldReceive('identify')->once()->andReturn(SpeakerMatchResult::noMatch(
            topScore: 0.838,
            secondScore: 0.751,
            reason: 'Margin below threshold',
            candidates: $candidates,
        ));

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
        // assertEquals, not assertSame: the metadata wrapper canonicalises JSON key order.
        $this->assertEquals($candidates, $fresh->metadata?->toArray()['talk_speaker']['predicted']['candidates'] ?? null);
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

        SpeakerProfile::factory()->create();

        $speaker = $this->mock(SpeakerIdentificationInterface::class);
        $speaker->shouldNotReceive('identify');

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
