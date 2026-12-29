<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Enums\ChurchServiceEvidenceKind;
use App\Enums\ChurchServiceProposalStatus;
use App\Enums\ChurchServiceSource;
use App\Enums\ServiceSectionType;
use App\Models\ChurchService;
use App\Models\ChurchServiceItemAssertion;
use App\Models\ChurchServiceMergeProposal;
use App\Models\ChurchServiceSourceRecord;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\User;
use App\Services\Sermon\SermonExtractionPlanResolver;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Storage;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\Test;
use Tests\DuskTestCase;

class ChurchServiceEvidenceReviewTest extends DuskTestCase
{
    use DatabaseTruncation;

    #[Test]
    public function a_volunteer_can_leave_a_question_and_return_without_resolving_it(): void
    {
        $service = ChurchService::factory()->create(['needs_review' => false]);
        $log = MediaProcessingLog::factory()->livestream()->completed()->create(['church_service_id' => $service->id]);
        $talk = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk,
            'needs_manual_review' => true,
            'title' => 'A family talk',
        ]);

        $this->browse(function (Browser $browser) use ($service, $talk): void {
            $browser->resize(390, 844)->loginAs(User::factory()->crockenhillAdmin()->create())
                ->visit("/admin/services/{$service->id}")
                ->waitForText('What kind of talk was this?')
                ->press('I’m not sure — leave for later')
                ->waitForText('Still to check')
                ->assertMissing("@talk-type-{$talk->id}")
                ->press('Return to this question')
                ->waitFor("@talk-type-{$talk->id}")
                ->assertSee('A family talk')
                ->assertDontSee('All checks complete');
        });

        $this->assertTrue($talk->refresh()->needs_manual_review);
    }

    #[Test]
    public function a_talk_ending_can_be_chosen_by_ear_without_publishing_or_saving(): void
    {
        $service = ChurchService::factory()->create(['needs_review' => false]);
        $log = MediaProcessingLog::factory()->livestream()->completed()->create(['church_service_id' => $service->id]);
        $path = 'sermons/audio/dusk-'.$log->processing_id.'.wav';
        $talk = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk,
            'title' => 'The keys of the kingdom',
            'start_time' => 720,
            'end_time' => 750,
            'needs_manual_review' => true,
            'extracted_audio_path' => $path,
            'asset_disk' => 'public',
            'metadata' => ['publication_candidate_extraction' => ['processing_id' => $log->processing_id, 'segments' => [
                ['start_time' => 710, 'end_time' => 720], // Preceding reading.
                ['start_time' => 725, 'end_time' => 745], // Five seconds removed at the join.
            ]], 'short_talk_boundary' => ['following_sections' => [['title' => 'Prayer for the persecuted church']]]],
        ]);
        $transcript = 'temp/service_transcript_'.$log->processing_id.'.json';
        Storage::disk('local')->put($transcript, json_encode(['duration' => 900, 'source' => 'mock', 'cues' => [
            ['start' => 730, 'end' => 740, 'text' => 'Jesus gives his people the keys of the kingdom of heaven.'],
            ['start' => 743, 'end' => 747, 'text' => 'So remember that this week, whatever else you may be doing.'],
            ['start' => 747.5, 'end' => 750, 'text' => 'Well, let’s turn to prayer.'],
        ]], JSON_THROW_ON_ERROR));
        $log->putServiceTranscriptPath($transcript);

        // Thirty seconds of silent 8 kHz PCM, so the browser can seek without a network fixture.
        $bytes = 8000 * 30;
        $wav = 'RIFF'.pack('V', $bytes + 36).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8)
            .'data'.pack('V', $bytes).str_repeat(chr(128), $bytes);
        Storage::disk('public')->put($path, $wav);

        try {
            $this->browse(function (Browser $browser) use ($service, $talk): void {
                $field = "#sectionEdits-{$talk->id}-end_time";
                $browser->resize(390, 844)->loginAs(User::factory()->crockenhillAdmin()->create())
                    ->visit("/admin/services/{$service->id}")
                    ->click("@adjust-{$talk->id}")
                    ->waitFor($field)
                    ->assertSee('How this clip ends')
                    ->assertSee('Jesus gives his people the keys')
                    ->assertSee('The clip cuts across this line')
                    ->assertDontSeeIn("[data-talk-ending='{$talk->id}']", 'let’s turn to prayer')
                    ->assertInputValue($field, '12:30.000')
                    ->scrollIntoView("[data-talk-ending='{$talk->id}']")->screenshot('talk-ending-phone')
                    ->press('Play last 20 seconds')
                    ->waitUntil("document.querySelector('[data-check] audio').currentTime >= 10");
                $browser->script("const audio = document.querySelector('[data-check] audio'); audio.pause(); audio.currentTime = 25");
                $browser->waitUntil("document.querySelector('[data-check] audio').currentTime === 25")
                    ->press('End here')
                    ->assertInputValue($field, '12:20.000') // 10 seconds in the first span, 15 into the second.
                    ->press('Preview new ending')
                    ->waitUntil("document.querySelector('[data-check] audio').currentTime >= 5 && document.querySelector('[data-check] audio').currentTime < 8")
                    ->clear($field)->type($field, '12:02')
                    ->press('Preview new ending')
                    ->waitForText('Choose an ending within a part of the recording included in this clip.')
                    ->assertDontSee('Publish this clip')
                    ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
            });
        } finally {
            Storage::disk('public')->delete($path);
            Storage::disk('local')->delete($transcript);
        }

        $this->assertSame(750.0, (float) $talk->refresh()->end_time);
    }

    public function test_keyboard_review_supports_accept_reject_and_custom_values(): void
    {
        $admin = User::factory()->crockenhillAdmin()->create();
        $service = ChurchService::factory()->create();
        $email = $this->createProposal($service, ChurchServiceSource::Email, 'Email item');
        $openLp = $this->createProposal($service, ChurchServiceSource::OpenLp, 'OpenLP item');

        $this->browse(function (Browser $browser) use ($admin, $service, $email, $openLp): void {
            $browser->loginAs($admin)
                ->visit("/admin/services/{$service->id}")
                ->waitFor('#evidence-review')
                ->scrollIntoView('@final-manual-title-0')
                ->click('@final-manual-title-0')
                ->keys('@final-manual-title-0', ['{control}', 'a'])
                ->assertFocused('@final-manual-title-0')
                ->select("@proposal-decision-{$email->id}", 'rejected')
                ->select("@proposal-decision-{$openLp->id}", 'accepted')
                ->clear('@final-manual-title-0')
                ->type('@final-manual-title-0', 'Keyboard reviewed title')
                ->click('@complete-evidence-review')
                ->acceptDialog()
                ->waitForText('Selected evidence reviewed');
        });

        $this->assertSame(ChurchServiceProposalStatus::Rejected, $email->fresh()->status);
        $this->assertSame(ChurchServiceProposalStatus::Accepted, $openLp->fresh()->status);
        $this->assertSame('Keyboard reviewed title', $service->items()->firstOrFail()->title);
    }

    public function test_a_concurrent_proposal_disables_submission_and_warns_the_reviewer(): void
    {
        $admin = User::factory()->crockenhillAdmin()->create();
        $service = ChurchService::factory()->create();
        $this->createProposal($service, ChurchServiceSource::Email, 'Email item');

        $this->browse(function (Browser $browser) use ($admin, $service): void {
            $browser->loginAs($admin)
                ->visit("/admin/services/{$service->id}")
                ->waitFor('#evidence-review');

            $this->createProposal($service, ChurchServiceSource::OpenLp, 'Late OpenLP item');

            $browser->script('window.Livewire.all()[0].$wire.$refresh()');

            $browser->waitForText('New evidence arrived after this screen loaded.')
                ->assertAttribute('@complete-evidence-review', 'disabled', 'true');
        });
    }

    #[Test]
    public function a_sermon_composition_can_be_reviewed_with_the_keyboard_on_mobile(): void
    {
        $admin = User::factory()->crockenhillAdmin()->create();
        $service = ChurchService::factory()->create();
        $log = MediaProcessingLog::factory()->livestream()->completed()->create(['church_service_id' => $service->id, 'duration' => 400]);
        $reading = ServiceSection::factory()->create(['media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::BibleReading, 'title' => 'Separate reading', 'start_time' => 10, 'end_time' => 60, 'needs_manual_review' => false]);
        $sermon = ServiceSection::factory()->create(['media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon, 'title' => 'Reviewed sermon', 'start_time' => 100, 'end_time' => 300, 'needs_manual_review' => false]);
        $composition = app(SermonExtractionPlanResolver::class)->persistComposition($log);
        $this->assertTrue($composition['requires_review']);

        $this->browse(function (Browser $browser) use ($admin, $service, $reading, $sermon): void {
            $browser->resize(390, 844)->loginAs($admin)->visit("/admin/services/{$service->id}")
                ->waitFor("@include-{$sermon->id}-{$reading->id}")
                ->scrollIntoView("@include-{$sermon->id}-{$reading->id}")
                ->keys("@include-{$sermon->id}-{$reading->id}", '{space}')
                ->assertFocused("@include-{$sermon->id}-{$reading->id}")
                ->assertChecked("@include-{$sermon->id}-{$reading->id}")
                ->click("@save-section-{$sermon->id}")
                ->waitUntilMissing("@include-{$sermon->id}-{$reading->id}");
        });
        $this->assertSame([$reading->id, $sermon->id], $log->fresh()->processing_metadata->raw['sermon_composition']['selected_section_ids']);
        $this->assertFalse(app(SermonExtractionPlanResolver::class)->resolve($log->fresh())['metadata']['requires_review']);
    }

    private function createProposal(
        ChurchService $service,
        ChurchServiceSource $source,
        string $title,
    ): ChurchServiceMergeProposal {
        $record = ChurchServiceSourceRecord::factory()->create([
            'church_service_id' => $service->id,
            'source' => $source,
            'source_key' => "{$source->value}-{$title}",
        ]);
        ChurchServiceItemAssertion::factory()->create([
            'source_record_id' => $record->id,
            'assertion_key' => 'item-1',
            'source_position' => 1,
            'evidence_kind' => ChurchServiceEvidenceKind::Planned,
            'title' => $title,
            'normalized_title' => mb_strtolower($title),
        ]);

        return ChurchServiceMergeProposal::factory()->create([
            'church_service_id' => $service->id,
            'trigger_source_record_id' => $record->id,
            'base_canonical_revision' => $service->canonical_revision,
            'base_canonical_hash' => $service->canonical_hash,
            'proposed_items' => [[
                'canonical_identity' => 'custom:'.mb_strtolower($title),
                'position' => 1,
                'type' => 'custom',
                'section_type' => null,
                'source' => $source->value,
                'title' => $title,
                'source_title' => $title,
                'openlp_search_title' => null,
                'song_id' => null,
                'song_canonical_key' => null,
                'scripture_reference' => null,
                'occurrence_state' => 'planned_only',
                'metadata' => [],
            ]],
        ]);
    }
}
