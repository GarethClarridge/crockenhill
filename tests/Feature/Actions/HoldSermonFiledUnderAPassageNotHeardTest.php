<?php

declare(strict_types=1);

namespace Tests\Feature\Actions;

use App\Actions\HoldSermonFiledUnderAPassageNotHeard;
use App\Enums\RecordingAvailability;
use App\Enums\SermonReferenceProvenance;
use App\Models\Sermon;
use App\Services\Sermon\SuspectRecordingHold;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class HoldSermonFiledUnderAPassageNotHeardTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 194 was filed as Ephesians 4 ("How the Lord builds his Church?"); its audio reads and preaches
     * Matthew 14. 291 was filed as 2 Corinthians 12; its audio preaches 1 Samuel 22.
     */
    #[Test]
    #[TestWith(['Ephesians 4:7-16', 'Matthew 14:22-33', 'Our reading is Matthew chapter 14. Peter steps out of the boat onto the water and begins to sink.'])]
    #[TestWith(['2 Corinthians 12:1-10', '1 Samuel 22:1-23', 'Turn with me to 1 Samuel 22. David escapes to the cave of Adullam and Saul pursues him.'])]
    public function it_holds_a_sermon_whose_filed_passage_is_not_the_one_heard(string $filed, string $heard, string $transcript): void
    {
        $sermon = $this->filed($filed, ['preacher' => 'Bryan Martin']);

        $this->assertSame('raised', app(HoldSermonFiledUnderAPassageNotHeard::class)($sermon, $heard, $transcript));

        $sermon->refresh();
        $this->assertTrue($sermon->needs_preacher_review);
        $this->assertSame($filed, $sermon->recording_metadata[SuspectRecordingHold::KEY]['checks'][HoldSermonFiledUnderAPassageNotHeard::CHECK]['filed']);
        $this->assertSame($heard, $sermon->recording_metadata[SuspectRecordingHold::KEY]['checks'][HoldSermonFiledUnderAPassageNotHeard::CHECK]['heard']);
        $this->assertSame('sermons/audio/x.mp3', $sermon->audio_file_path, 'The check withdraws nothing.');
        $this->assertSame($filed, $sermon->reference);
        $this->assertSame('Bryan Martin', $sermon->preacher);
    }

    #[Test]
    public function it_accepts_a_heard_passage_that_overlaps_the_filed_one(): void
    {
        $sermon = $this->filed('Luke 18:31-43');

        $this->assertSame('clear', app(HoldSermonFiledUnderAPassageNotHeard::class)($sermon, 'Luke 18:35-43', 'Luke 18 begins with a blind man.'));
        $this->assertFalse($sermon->fresh()->needs_preacher_review);
    }

    /**
     * 899's analysis took the carols' opening reading, Matthew 2, though the sermon was on 2 Corinthians
     * 9:15. The sermon names its own passage, so it is not held.
     */
    #[Test]
    public function it_does_not_hold_a_sermon_that_names_its_filed_passage_after_another_opening_reading(): void
    {
        $sermon = $this->filed('2 Corinthians 9:15');

        $this->assertSame('clear', app(HoldSermonFiledUnderAPassageNotHeard::class)(
            $sermon,
            'Matthew 2:1-12',
            'We have heard Matthew chapter 2 read. But our text tonight is 2 Corinthians chapter 9, verse 15: thanks be to God for his indescribable gift.',
        ));
    }

    #[Test]
    public function it_makes_no_claim_without_a_heard_or_parseable_filed_passage(): void
    {
        $held = $this->filed('Ephesians 4:7-16');
        app(HoldSermonFiledUnderAPassageNotHeard::class)($held, 'Matthew 14:22-33', 'Matthew 14');

        $this->assertSame('no_claim', app(HoldSermonFiledUnderAPassageNotHeard::class)($held->fresh(), null, 'Matthew 14'));
        $this->assertTrue($held->fresh()->needs_preacher_review, 'An analysis that found nothing does not lift a hold.');

        $this->assertSame('no_claim', app(HoldSermonFiledUnderAPassageNotHeard::class)($this->filed('Various'), 'Matthew 14:22-33', 'Matthew 14'));
    }

    #[Test]
    public function it_withdraws_the_hold_once_the_filed_passage_is_corrected_or_cleared(): void
    {
        $sermon = $this->filed('Ephesians 4:7-16');
        app(HoldSermonFiledUnderAPassageNotHeard::class)($sermon, 'Matthew 14:22-33', 'Matthew 14');

        $sermon->update(['reference' => 'Matthew 14:22-33']);
        $this->assertSame('lifted', app(HoldSermonFiledUnderAPassageNotHeard::class)($sermon->fresh(), 'Matthew 14:22-33', 'Matthew 14'));

        $sermon->refresh();
        $this->assertFalse($sermon->needs_preacher_review);
        $this->assertNull($sermon->recording_metadata);
    }

    #[Test]
    public function it_leaves_a_hand_flagged_sermons_note_and_flag_when_its_own_hold_lifts(): void
    {
        $sermon = $this->filed('Ephesians 4:7-16', ['needs_preacher_review' => true, 'recording_metadata' => ['suspect_recording' => ['note' => 'By hand.']]]);
        app(HoldSermonFiledUnderAPassageNotHeard::class)($sermon, 'Matthew 14:22-33', 'Matthew 14');
        $sermon->refresh()->update(['reference' => 'Matthew 14:22-33']);

        app(HoldSermonFiledUnderAPassageNotHeard::class)($sermon->fresh(), 'Matthew 14:22-33', 'Matthew 14');

        $sermon->refresh();
        $this->assertTrue($sermon->needs_preacher_review);
        $this->assertSame(['note' => 'By hand.'], $sermon->recording_metadata['suspect_recording']);
    }

    #[Test]
    public function it_does_not_judge_a_reference_the_analysis_itself_wrote(): void
    {
        $sermon = $this->filed('Ephesians 4:7-16', ['reference_provenance' => SermonReferenceProvenance::AiAnalysis]);

        $this->assertSame('clear', app(HoldSermonFiledUnderAPassageNotHeard::class)($sermon, 'Matthew 14:22-33', 'Matthew 14'));
        $this->assertFalse($sermon->fresh()->needs_preacher_review);
    }

    #[Test]
    public function it_leaves_a_sermon_withdrawn_for_having_no_recording_alone(): void
    {
        $sermon = $this->filed('Ephesians 4:7-16', ['recording_availability' => RecordingAvailability::NoRecording]);

        $this->assertSame('clear', app(HoldSermonFiledUnderAPassageNotHeard::class)($sermon, 'Matthew 14:22-33', 'Matthew 14'));
        $this->assertFalse($sermon->fresh()->needs_preacher_review);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function filed(string $reference, array $attributes = []): Sermon
    {
        return Sermon::factory()->create([
            'reference' => $reference,
            'reference_provenance' => null,
            'audio_file_path' => 'sermons/audio/x.mp3',
            'needs_preacher_review' => false,
            'recording_metadata' => null,
            ...$attributes,
        ]);
    }
}
