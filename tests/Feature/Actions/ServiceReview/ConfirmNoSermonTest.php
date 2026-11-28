<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\ServiceReview;

use App\Actions\ServiceReview\ConfirmNoSermon;
use App\Enums\ProcessingStatus;
use App\Enums\SermonService;
use App\Enums\ServiceSectionType;
use App\Jobs\ExtractSermon;
use App\Jobs\ProposeSectionTalkTypes;
use App\Livewire\Admin\ChurchServices\ShowChurchService;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\User;
use App\Services\Media\Video\VideoExtractionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Canary 516 and 518, 11-28: a recording with its sermon missing was held with no sermon section and nothing to
 * answer, since only the structure model could assert that a service held no sermon.
 */
class ConfirmNoSermonTest extends TestCase
{
    use DatabaseTransactions;

    private const string WHY = 'The recording is silent after the first reading.';

    protected function setUp(): void
    {
        parent::setUp();

        config(['service-tracking.enabled' => true]);
    }

    #[Test]
    public function confirming_no_sermon_records_who_said_so_and_resumes_the_run(): void
    {
        Queue::fake();
        [$service, $run] = $this->heldRun(ServiceSectionType::BibleReading);
        $admin = User::factory()->admin()->create();

        Livewire::actingAs($admin)->test(ShowChurchService::class, ['churchService' => $service])
            ->assertSee('Confirm no sermon')
            ->set("noSermonExplanation.{$run->id}", self::WHY)
            ->call('confirmNoSermon', $run->id)
            ->assertHasNoErrors();

        $run->refresh();
        $this->assertSame(self::WHY, $run->assertedSermonAbsence()?->explanation);
        $this->assertSame('confirmed', $run->manualReviewMetadata()['status']);
        $this->assertSame($admin->id, $run->manualReviewMetadata()['confirmed_by_user_id']);
        $this->assertSame(ProcessingStatus::Pending, $run->status);
        $this->assertNotNull($service->fresh()?->occasion_confirmed_at);
        $this->assertFalse($run->assertsUnconfirmedSermonAbsence(), 'the operator is the confirmation');
        Queue::assertPushed(ProposeSectionTalkTypes::class,
            static fn (ProposeSectionTalkTypes $job): bool => str_contains(implode('', $job->chained), class_basename(ExtractSermon::class)));
    }

    /** The point of the answer: the resumed extraction ends the run on its no-sermon path, cutting nothing. */
    #[Test]
    public function extraction_then_concludes_the_run_without_a_sermon(): void
    {
        Queue::fake();
        [, $run] = $this->heldRun(ServiceSectionType::BibleReading);
        app(ConfirmNoSermon::class)->execute($run, self::WHY, User::factory()->admin()->create()->id);
        $extractor = $this->createMock(VideoExtractionService::class);
        $extractor->expects($this->never())->method('extractMedia');
        $this->instance(VideoExtractionService::class, $extractor);

        app()->call([new ExtractSermon($run->refresh()), 'handle']);

        $this->assertSame('skipped', $run->processingSteps()->where('step', 'extract_sermon')->first()?->status->value);
        $this->assertStringContainsString(self::WHY, (string) $run->processingSteps()->where('step', 'extract_sermon')->first()?->message);
        $this->assertNotSame('manual_review_required', $run->fresh()?->current_step);
    }

    #[Test]
    public function no_sermon_needs_an_explanation(): void
    {
        Queue::fake();
        [$service, $run] = $this->heldRun(ServiceSectionType::BibleReading);

        Livewire::actingAs(User::factory()->admin()->create())->test(ShowChurchService::class, ['churchService' => $service])
            ->set("noSermonExplanation.{$run->id}", '  ')
            ->call('confirmNoSermon', $run->id);

        $this->assertNull($run->fresh()?->assertedSermonAbsence());
        $this->assertSame('manual_review_required', $run->fresh()?->current_step);
        Queue::assertNothingPushed();
    }

    /** A sermon section says there is one: that is answered by choosing its parts, never by saying there is none. */
    #[Test]
    public function no_sermon_is_not_offered_for_a_run_with_a_sermon_section(): void
    {
        Queue::fake();
        [$service, $run] = $this->heldRun(ServiceSectionType::Sermon);

        Livewire::actingAs(User::factory()->admin()->create())->test(ShowChurchService::class, ['churchService' => $service])
            ->assertDontSee('Confirm no sermon')
            ->set("noSermonExplanation.{$run->id}", self::WHY)
            ->call('confirmNoSermon', $run->id);

        $this->assertNull($run->fresh()?->assertedSermonAbsence());
        Queue::assertNothingPushed();
    }

    /** @return array{0: ChurchService, 1: MediaProcessingLog} */
    private function heldRun(ServiceSectionType $type): array
    {
        $service = ChurchService::factory()->create(['date' => '2009-05-10', 'service' => SermonService::Morning, 'occasion' => null, 'occasion_confirmed_at' => null]);
        $run = MediaProcessingLog::factory()->livestream()->create([
            'church_service_id' => $service->id,
            'extracted_date' => '2009-05-10',
            'extracted_service' => SermonService::Morning->value,
            'sermon_id' => null,
            'status' => ProcessingStatus::Failed,
            'current_step' => 'manual_review_required',
            'processing_metadata' => ['manual_review' => ['status' => 'required', 'reason_code' => 'sermon_composition_review',
                'reason_message' => 'Resolve the identified sermon sections and uncovered speech before extraction.']],
        ]);
        ServiceSection::factory()->create(['media_processing_log_id' => $run->id, 'section_type' => $type, 'start_time' => 0.0, 'end_time' => 92.0]);

        return [$service, $run];
    }
}
