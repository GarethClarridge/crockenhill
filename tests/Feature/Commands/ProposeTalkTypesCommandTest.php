<?php

declare(strict_types=1);

namespace Tests\Feature\Commands;

use App\Contracts\TalkTypeClassifier;
use App\Data\TalkTypeInput;
use App\Data\TalkTypeProposal;
use App\Enums\ProcessingStatus;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Enums\TalkType;
use App\Jobs\AutoPublishServiceSection;
use App\Jobs\ProposeSectionTalkTypes;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\TalkTypeProposer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProposeTalkTypesCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        config(['filesystems.disks.b4' => ['driver' => 'local', 'root' => storage_path('scratch/talk-type-build-20261115-b4/test-artifacts')], 'media-processing.storage.service_artifact_disk' => 'b4']);
    }

    #[Test]
    public function preview_writes_nothing(): void
    {
        $section = $this->section();
        $before = $section->fresh()->getRawOriginal();
        $runBefore = $section->processingLog->fresh()->getRawOriginal();
        $this->mock(TalkTypeClassifier::class)->shouldNotReceive('classify');
        Bus::fake();
        Queue::fake();
        $this->artisan('service:propose-talk-types', ['--section' => [$section->id]])
            ->expectsOutputToContain('eligible new')->assertSuccessful();
        $this->assertSame($before, $section->fresh()->getRawOriginal());
        $this->assertSame($runBefore, $section->processingLog->fresh()->getRawOriginal());
        Bus::assertNothingDispatched();
        Queue::assertNothingPushed();
    }

    #[Test]
    public function apply_calls_only_the_proposer(): void
    {
        $section = $this->section();
        $before = $section->fresh()->getRawOriginal();
        $runBefore = $section->processingLog->fresh()->getRawOriginal();
        $this->mock(TalkTypeClassifier::class)->shouldReceive('classify')->once()
            ->withArgs(fn (TalkTypeInput $input, TalkTypeProposal $rules): bool => $input->sectionId === $section->id && $rules->signals['needs_model'])
            ->andReturn($this->answer());
        Bus::fake();
        Queue::fake();
        $this->artisan('service:propose-talk-types', ['--run' => $section->media_processing_log_id, '--apply' => true])->assertSuccessful();
        $after = $section->fresh()->getRawOriginal();
        unset($before['metadata'], $before['updated_at'], $after['metadata'], $after['updated_at']);
        $this->assertSame($before, $after);
        $this->assertSame($runBefore, $section->processingLog->fresh()->getRawOriginal());
        $talk = $section->fresh()->metadata->talkType->raw;
        $this->assertSame('church_update', $talk['proposed']);
        $this->assertSame('talk-type-prompt-1', $talk['versions']['prompt']);
        $this->assertSame('talk-type-rules-1', $talk['versions']['rules']);
        Bus::assertNothingDispatched();
        Queue::assertNothingPushed();
        $before = $section->fresh()->getRawOriginal();
        $this->artisan('service:propose-talk-types', ['--section' => [$section->id], '--apply' => true])->expectsOutputToContain('unchanged')->assertSuccessful();
        $this->assertSame($before, $section->fresh()->getRawOriginal());
    }

    #[Test]
    public function excluded_superseded_and_unstable_sections_are_not_classified(): void
    {
        $sections = [];
        foreach ([ProcessingStatus::Pending, ProcessingStatus::Processing, ProcessingStatus::Cancelled] as $status) {
            $s = $this->section();
            $s->processingLog->update(['status' => $status]);
            $sections[] = $s;
        }
        $excluded = $this->section();
        $excluded->processingLog->update(['processing_metadata' => ['exclusion' => ['reason' => MediaProcessingLog::EXCLUSION_REASON_DUPLICATE_RECORDING]]]);
        $sections[] = $excluded;
        $superseded = $this->section();
        $superseded->processingLog->update(['superseded_at' => now()]);
        $sections[] = $superseded;
        $unstable = $this->section();
        ServiceSection::factory()->create(['media_processing_log_id' => $unstable->media_processing_log_id, 'church_service_item_id' => null, 'section_type' => ServiceSectionType::BibleReading, 'start_time' => 140, 'end_time' => 180]);
        $sections[] = $unstable;
        $upstream = $this->section();
        $upstream->processingLog->update(['status' => ProcessingStatus::Failed, 'current_step' => 'detect_service_structure']);
        $sections[] = $upstream;
        $rejected = $this->section();
        $rejected->processingLog->update(['status' => ProcessingStatus::Failed, 'current_step' => 'manual_review_required', 'processing_metadata' => ['manual_review' => ['reason_code' => 'llm_structure_validation_failed']]]);
        $sections[] = $rejected;
        $overlap = $this->section();
        ServiceSection::factory()->create(['media_processing_log_id' => $overlap->media_processing_log_id, 'church_service_item_id' => null, 'section_type' => ServiceSectionType::Sermon, 'start_time' => 120, 'end_time' => 900]);
        $sections[] = $overlap;
        $before = array_map(fn (ServiceSection $s): array => $s->fresh()->getRawOriginal(), $sections);
        $this->mock(TalkTypeClassifier::class)->shouldNotReceive('classify');
        $this->artisan('service:propose-talk-types', ['--section' => array_map(fn (ServiceSection $s): int => $s->id, $sections), '--apply' => true])->expectsOutputToContain('skipped')->assertSuccessful();
        $this->assertSame($before, array_map(fn (ServiceSection $s): array => $s->fresh()->getRawOriginal(), $sections));
    }

    #[Test]
    public function per_section_failure_is_bounded_and_does_not_stop_other_sections(): void
    {
        $first = $this->section();
        $second = $this->section();
        $this->mock(TalkTypeClassifier::class)->shouldReceive('classify')->times(4)
            ->andReturnUsing(function (TalkTypeInput $input) use ($first): TalkTypeProposal {
                if ($input->sectionId === $first->id) {
                    throw new \RuntimeException('Temporary provider failure');
                }

                return $this->answer();
            });
        $this->artisan('service:propose-talk-types', ['--section' => [$first->id, $second->id], '--apply' => true])->assertFailed();
        $failed = $first->fresh()->metadata->talkType->proposal();
        $this->assertNull($failed->proposed);
        $this->assertSame('unresolved', $failed->status);
        $this->assertSame(3, $failed->provenance['attempts']);
        $this->assertTrue($failed->signals['retry_exhausted']);
        $this->assertSame(TalkType::ChurchUpdate, $second->fresh()->metadata->talkType->proposed);
    }

    #[Test]
    public function rules_decide_before_the_model_and_unknown_service_family_answers_stay_unresolved(): void
    {
        $rule = $this->section();
        Storage::disk('b4')->put('service-transcripts/b4-'.$rule->media_processing_log_id.'.json', json_encode(['cues' => [['start' => 100, 'end' => 160, 'text' => 'Today we continue our Catechism series.']], 'duration' => 300, 'source' => 'sidecar'], JSON_THROW_ON_ERROR));
        $unknown = $this->section();
        $unknown->processingLog->update(['extracted_service' => null]);
        $this->mock(TalkTypeClassifier::class)->shouldReceive('classify')->once()
            ->withArgs(fn (TalkTypeInput $input): bool => $input->sectionId === $unknown->id)
            ->andReturn(new TalkTypeProposal(proposed: TalkType::ChildrensTalk, disposition: 'proposed', confidence: 0.9, decidedBy: 'model', reasons: ['family cues']));
        app(TalkTypeProposer::class)->propose($rule);
        app(TalkTypeProposer::class)->propose($unknown);
        $this->assertSame('rule', $rule->fresh()->metadata->talkType->proposal()->decidedBy);
        $this->assertSame('unresolved', $unknown->fresh()->metadata->talkType->proposal()->status);
        $this->assertNull($unknown->fresh()->metadata->talkType->proposed);
    }

    #[Test]
    public function input_versions_and_explicit_refresh_are_identity_bound(): void
    {
        $section = $this->section();
        $proposer = app(TalkTypeProposer::class);
        $a = $proposer->input($section);
        config(['media-processing.talk_type.reasoning_effort' => 'high']);
        $b = $proposer->input($section);
        $this->assertNotSame($a->inputHash(), $b->inputHash());
        $this->assertNotSame($b->inputHash(), $proposer->input($section, 'evaluation sample B4')->inputHash());
        $versions = $b->versions;
        $versions['rules'] .= '-changed';
        $this->assertNotSame($b->inputHash(), (new TalkTypeInput($b->sectionId, $b->evidence, $b->provenance, $versions))->inputHash());
        $versions = $b->versions;
        $versions['prompt'] .= '-changed';
        $this->assertNotSame($b->inputHash(), (new TalkTypeInput($b->sectionId, $b->evidence, $b->provenance, $versions))->inputHash());
    }

    #[Test]
    public function changed_inputs_or_run_state_in_flight_are_refused(): void
    {
        $section = $this->section();
        $this->mock(TalkTypeClassifier::class)->shouldReceive('classify')->once()->andReturnUsing(function () use ($section): TalkTypeProposal {
            $section->processingLog->update(['status' => ProcessingStatus::Processing]);

            return $this->answer();
        });
        $this->assertSame('ineligible', app(TalkTypeProposer::class)->propose($section));
        $this->assertNull($section->fresh()->metadata->talkType);
    }

    #[Test]
    public function settled_detection_only_and_post_review_sections_need_no_media(): void
    {
        $section = $this->section();
        $section->processingLog->update(['status' => ProcessingStatus::Failed, 'current_step' => 'manual_review_required']);
        $this->mock(TalkTypeClassifier::class)->shouldReceive('classify')->once()->andReturn($this->answer());
        $this->artisan('service:propose-talk-types', ['--run' => $section->media_processing_log_id, '--apply' => true])->assertSuccessful();
        $this->assertNull($section->fresh()->extracted_audio_path);
    }

    #[Test]
    public function chain_job_uses_the_same_proposer_and_continues_after_terminal_model_failure(): void
    {
        $first = $this->section();
        $second = ServiceSection::factory()->create(['media_processing_log_id' => $first->media_processing_log_id, 'church_service_item_id' => null, 'section_order' => 2, 'section_type' => ServiceSectionType::ShortTalk, 'title' => 'Update', 'start_time' => 200, 'end_time' => 260, 'metadata' => ['transcript' => 'An update.']]);
        $first->processingLog->update(['status' => ProcessingStatus::Processing]);
        $this->mock(TalkTypeClassifier::class)->shouldReceive('classify')->times(4)->andReturnUsing(fn (TalkTypeInput $input): TalkTypeProposal => $input->sectionId === $first->id ? new TalkTypeProposal(status: 'failed', reasons: ['Invalid response']) : $this->answer());
        Bus::fake();
        (new ProposeSectionTalkTypes($first->processingLog->fresh()))->handle(app(TalkTypeProposer::class));
        $this->assertSame('unresolved', $first->fresh()->metadata->talkType->proposal()->status);
        $this->assertSame(TalkType::ChurchUpdate, $second->fresh()->metadata->talkType->proposed);
        Bus::assertNothingDispatched();
    }

    #[Test]
    public function explicit_selection_is_required(): void
    {
        $this->artisan('service:propose-talk-types')->assertFailed();
        $this->artisan('service:propose-talk-types', ['--section' => ['bad']])->assertFailed();
        $this->artisan('service:propose-talk-types', ['--section' => [1], '--run' => 1])->assertFailed();
    }

    #[Test]
    public function testimony_conflicts_report_reviewed_type_and_publication_state_without_clearing_them(): void
    {
        $section = $this->section();
        $section->update(['metadata' => ['talk_type' => ['reviewed' => ['value' => 'church_update']]]]);
        $before = $section->fresh()->publicationTalkType();
        $this->mock(TalkTypeClassifier::class)->shouldReceive('classify')->once()->andReturn(new TalkTypeProposal(
            proposed: TalkType::Testimony, disposition: 'proposed', confidence: 0.9, decidedBy: 'model',
            reasons: ['A personal account.'], signals: ['testimony_risk' => true, 'g10_withheld_by_default' => true],
        ));
        $this->artisan('service:propose-talk-types', ['--section' => [$section->id], '--apply' => true])
            ->expectsOutputToContain('testimony_risk=yes reviewed_type=church_update publication_status=not_applicable')->assertSuccessful();
        $this->assertSame($before, $section->fresh()->publicationTalkType());
    }

    #[Test]
    public function rerun_applies_automatic_confirmation_to_an_unchanged_proposal_without_a_model_call(): void
    {
        $section = $this->section();
        $this->mock(TalkTypeClassifier::class)->shouldReceive('classify')->once()
            ->andReturn(new TalkTypeProposal(proposed: TalkType::ChildrensTalk, disposition: 'proposed', confidence: 0.97, decidedBy: 'model', reasons: ['family']));
        $this->artisan('service:propose-talk-types', ['--section' => [$section->id], '--apply' => true])
            ->expectsOutputToContain('confirmed_automatically=childrens_talk')->assertSuccessful();

        $metadata = $section->fresh()->metadata->toArray();
        unset($metadata['talk_type']['reviewed']);
        $section->update(['metadata' => $metadata]);
        $this->assertNull($section->fresh()->publicationTalkType());

        $this->artisan('service:propose-talk-types', ['--section' => [$section->id], '--apply' => true])
            ->expectsOutputToContain('confirmed_automatically=childrens_talk')->assertSuccessful();
        $reviewed = $section->fresh()->metadata->talkType->reviewed;
        $this->assertSame('childrens_talk', $reviewed['value']);
        $this->assertSame('automatic', $reviewed['source']);

        $before = $section->fresh()->getRawOriginal();
        $this->artisan('service:propose-talk-types', ['--section' => [$section->id], '--apply' => true])->assertSuccessful();
        $this->assertSame($before, $section->fresh()->getRawOriginal());
    }

    /**
     * Settled edge work (a song's musical introduction, lyric edge extension, publication
     * boundaries) deliberately leaves neighbours overlapping at their shared edge. That is a
     * settled outline, not an unstable one; 73 talks went unassessed locally because of it.
     */
    #[Test]
    public function an_edge_overlap_left_by_settled_edge_work_does_not_block_a_proposal(): void
    {
        $section = $this->section();
        ServiceSection::factory()->create(['media_processing_log_id' => $section->media_processing_log_id, 'church_service_item_id' => null, 'section_order' => 2, 'section_type' => ServiceSectionType::Song, 'start_time' => 150, 'end_time' => 400]);
        $this->mock(TalkTypeClassifier::class)->shouldReceive('classify')->once()->andReturn($this->answer());

        $this->artisan('service:propose-talk-types', ['--section' => [$section->id], '--apply' => true])
            ->expectsOutputToContain($section->id.' stored')->assertSuccessful();

        $this->assertSame('church_update', $section->fresh()->metadata->talkType->raw['proposed']);
    }

    #[Test]
    public function a_refused_chain_attempt_records_why_and_against_which_input(): void
    {
        $section = $this->section();
        ServiceSection::factory()->create(['media_processing_log_id' => $section->media_processing_log_id, 'church_service_item_id' => null, 'section_order' => 2, 'section_type' => ServiceSectionType::Sermon, 'start_time' => 120, 'end_time' => 900]);
        $section->processingLog->update(['status' => ProcessingStatus::Processing]);
        $this->mock(TalkTypeClassifier::class)->shouldNotReceive('classify');
        Log::spy();

        (new ProposeSectionTalkTypes($section->processingLog->fresh()))->handle(app(TalkTypeProposer::class));

        $record = $section->fresh()->metadata->toArray()['talk_type_assessment'] ?? null;
        $this->assertSame(['unstable_outline'], $record['skipped_reasons'] ?? null);
        $this->assertSame(app(TalkTypeProposer::class)->input($section)->inputHash(), $record['input_hash']);
        $this->assertNull($section->fresh()->metadata->talkType);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Talk-type assessment refused for a section'
            && $context['section_id'] === $section->id && $context['reasons'] === ['unstable_outline']);
    }

    #[Test]
    public function a_stored_proposal_clears_an_earlier_refusal_record(): void
    {
        $section = $this->section();
        $section->update(['metadata' => [...$section->metadata->toArray(), 'talk_type_assessment' => ['skipped_reasons' => ['unstable_outline'], 'input_hash' => 'old', 'at' => now()->toIso8601String()]]]);
        $this->mock(TalkTypeClassifier::class)->shouldReceive('classify')->once()->andReturn($this->answer());

        app(TalkTypeProposer::class)->propose($section);

        $this->assertArrayNotHasKey('talk_type_assessment', $section->fresh()->metadata->toArray());
    }

    /**
     * Outlines change through many routes (merges, ensemble answers, edge work, re-detection);
     * the sweep catches every one by comparing each talk's current input with its last attempt.
     */
    #[Test]
    public function the_unassessed_sweep_proposes_only_talks_whose_input_changed_since_their_last_attempt(): void
    {
        $this->mock(TalkTypeClassifier::class)->shouldReceive('classify')->times(4)->andReturn($this->answer());
        $proposer = app(TalkTypeProposer::class);
        $missing = $this->section();
        $current = $this->section();
        $changed = $this->section();
        $answered = $this->section();
        $refused = $this->section();
        ServiceSection::factory()->create(['media_processing_log_id' => $refused->media_processing_log_id, 'church_service_item_id' => null, 'section_order' => 2, 'section_type' => ServiceSectionType::Sermon, 'start_time' => 120, 'end_time' => 900]);
        $proposer->propose($current);
        $proposer->propose($changed);
        $answered->update(['metadata' => [...$answered->metadata->toArray(), 'talk_type' => ['proposed' => 'church_update', 'reviewed' => ['value' => 'testimony', 'source' => 'operator']]]]);
        ServiceSection::factory()->create(['media_processing_log_id' => $changed->media_processing_log_id, 'church_service_item_id' => null, 'section_order' => 2, 'section_type' => ServiceSectionType::Song, 'start_time' => 200, 'end_time' => 260]);
        $currentBefore = $current->fresh()->getRawOriginal();
        $answeredBefore = $answered->fresh()->getRawOriginal();
        $refusedBefore = $refused->fresh()->getRawOriginal();

        $this->artisan('service:propose-talk-types', ['--unassessed' => true])
            ->expectsOutputToContain($missing->id.' eligible new')
            ->expectsOutputToContain($changed->id.' eligible changed')
            ->expectsOutputToContain($refused->id.' skipped: unstable_outline')
            ->doesntExpectOutputToContain($current->id.' eligible')
            ->doesntExpectOutputToContain($answered->id.' eligible')
            ->assertSuccessful();
        $this->assertNull($missing->fresh()->metadata->talkType);

        $this->artisan('service:propose-talk-types', ['--unassessed' => true, '--apply' => true])->assertSuccessful();

        $this->assertSame('church_update', $missing->fresh()->metadata->talkType->raw['proposed']);
        $this->assertCount(1, $changed->fresh()->metadata->talkType->raw['proposal_history']);
        $this->assertSame($currentBefore, $current->fresh()->getRawOriginal());
        $this->assertSame($answeredBefore, $answered->fresh()->getRawOriginal());
        $this->assertSame($refusedBefore, $refused->fresh()->getRawOriginal());
    }

    #[Test]
    public function the_unassessed_sweep_excludes_explicit_selection(): void
    {
        $section = $this->section();
        $this->artisan('service:propose-talk-types', ['--unassessed' => true, '--section' => [$section->id]])->assertFailed();
        $this->artisan('service:propose-talk-types', ['--unassessed' => true, '--run' => $section->media_processing_log_id])->assertFailed();
    }

    #[Test]
    public function an_automatic_confirmation_outside_the_chain_hands_a_pending_talk_to_automatic_publication(): void
    {
        $section = $this->namedPendingTalk();
        $this->mock(TalkTypeClassifier::class)->shouldReceive('classify')->once()
            ->andReturn(new TalkTypeProposal(proposed: TalkType::ChildrensTalk, disposition: 'proposed', confidence: 0.97, decidedBy: 'model', reasons: ['family']));
        Bus::fake([AutoPublishServiceSection::class]);

        $this->artisan('service:propose-talk-types', ['--section' => [$section->id], '--apply' => true])
            ->expectsOutputToContain('confirmed_automatically=childrens_talk')->assertSuccessful();
        Bus::assertDispatchedTimes(AutoPublishServiceSection::class, 1);

        // An explicit re-run of an unchanged, confirmed proposal hands it over again; the job re-judges.
        $this->artisan('service:propose-talk-types', ['--section' => [$section->id], '--apply' => true])->expectsOutputToContain('unchanged')->assertSuccessful();
        Bus::assertDispatchedTimes(AutoPublishServiceSection::class, 2);
    }

    /** In the chain, candidate preparation comes next and decides publication; a queued publish would race its re-cut. */
    #[Test]
    public function the_chain_leaves_publication_to_candidate_preparation(): void
    {
        $section = $this->namedPendingTalk();
        $section->processingLog->update(['status' => ProcessingStatus::Processing]);
        $this->mock(TalkTypeClassifier::class)->shouldReceive('classify')->once()
            ->andReturn(new TalkTypeProposal(proposed: TalkType::ChildrensTalk, disposition: 'proposed', confidence: 0.97, decidedBy: 'model', reasons: ['family']));
        Bus::fake([AutoPublishServiceSection::class]);

        (new ProposeSectionTalkTypes($section->processingLog->fresh()))->handle(app(TalkTypeProposer::class));

        $this->assertSame(TalkType::ChildrensTalk, $section->fresh()->publicationTalkType());
        Bus::assertNotDispatched(AutoPublishServiceSection::class);
    }

    #[Test]
    public function mixed_explicit_selection_reports_each_superseded_id(): void
    {
        $kept = $this->section();
        $old = $this->section();
        $old->processingLog->update(['superseded_at' => now()]);
        $this->mock(TalkTypeClassifier::class)->shouldNotReceive('classify');
        $this->artisan('service:propose-talk-types', ['--section' => [$kept->id, $old->id]])
            ->expectsOutputToContain($old->id.' skipped: missing_or_superseded')->assertSuccessful();
    }

    private function namedPendingTalk(): ServiceSection
    {
        $section = $this->section();
        $section->update([
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval,
            'metadata' => [...$section->metadata->toArray(), 'talk_speaker' => ['reviewed' => ['preacher_id' => null, 'preacher_name' => 'Visiting Speaker', 'source' => 'manual', 'confidence' => null]]],
        ]);

        return $section->refresh();
    }

    private function section(): ServiceSection
    {
        $run = MediaProcessingLog::factory()->livestream()->completed()->create(['extracted_service' => 'morning', 'current_step' => 'cleanup']);
        Storage::disk('b4')->put('service-transcripts/b4-'.$run->id.'.json', json_encode(['cues' => [['start' => 100, 'end' => 160, 'text' => 'An update about the event.'], ['start' => 200, 'end' => 260, 'text' => 'Another event report.']], 'duration' => 300, 'source' => 'sidecar'], JSON_THROW_ON_ERROR));
        $run->putServiceTranscriptPath('service-transcripts/b4-'.$run->id.'.json');

        return ServiceSection::factory()->create(['media_processing_log_id' => $run->id, 'church_service_item_id' => null, 'section_order' => 1, 'section_type' => ServiceSectionType::ShortTalk, 'title' => 'Update', 'start_time' => 100, 'end_time' => 160, 'metadata' => ['transcript' => 'An update about the event.']]);
    }

    private function answer(): TalkTypeProposal
    {
        return new TalkTypeProposal(proposed: TalkType::ChurchUpdate, disposition: 'proposed', confidence: 0.8, reasons: ['A report about the event.'], decidedBy: 'model');
    }
}
