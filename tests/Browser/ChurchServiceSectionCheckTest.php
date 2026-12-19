<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Data\ChurchServiceTranscript;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\User;
use App\Services\ChurchService\SectionPublication\TalkReplacementApproval;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\Test;
use Tests\DuskTestCase;

/**
 * Review question redesign step 3 (docs/plans/SERVICE-REVIEW-2026-12-12.md): a talk check plays
 * its introduction and opening words from the archived recording, then stops.
 */
class ChurchServiceSectionCheckTest extends DuskTestCase
{
    use DatabaseTruncation;

    /** @var list<string> */
    private array $localFiles = [];

    /** @var list<string> */
    private array $publicFiles = [];

    protected function tearDown(): void
    {
        Storage::disk('local')->delete($this->localFiles);
        Storage::disk('public')->delete($this->publicFiles);
        parent::tearDown();
    }

    #[Test]
    public function an_admin_can_compare_recordings_and_only_decide_the_current_cut(): void
    {
        $service = ChurchService::factory()->create();
        $run = MediaProcessingLog::factory()->livestream()->completed()->create(['church_service_id' => $service->id]);
        // Dusk's child process inherits local encoder overrides absent from the browser server.
        config(['media-processing.video_extraction.encoder' => 'libx264', 'media-processing.video_extraction.reencode_preset' => 'faster']);
        $old = "sermons/audio/dusk-{$run->id}-".Str::uuid().'.wav';
        $new = "sermons/sections/dusk-{$run->id}-".Str::uuid().'.wav';
        foreach ([$old, $new] as $path) {
            $bytes = 8000 * 10;
            Storage::disk('public')->put($path, 'RIFF'.pack('V', $bytes + 36).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8)
                .'data'.pack('V', $bytes).str_repeat(chr(128), $bytes));
            $this->publicFiles[] = $path;
        }
        $video = 'sermons/video/dusk-'.Str::uuid().'.webm';
        $this->publicFiles[] = $video;
        Storage::disk('public')->makeDirectory('sermons/video');
        Process::run(['ffmpeg', '-f', 'lavfi', '-i', 'testsrc2=size=160x90:rate=5:duration=10',
            '-c:v', 'libvpx', Storage::disk('public')->path($video)])->throw();
        $release = Sermon::factory()->create(['asset_disk' => 'public', 'audio_file_path' => $old, 'video_file_path' => $video]);
        $talk = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id, 'section_type' => ServiceSectionType::ShortTalk,
            'publication_status' => ServiceSectionPublicationStatus::Published, 'published_sermon_id' => $release->id,
            'asset_disk' => 'public', 'extracted_audio_path' => $new, 'extracted_video_path' => $video,
            'needs_manual_review' => false, 'confidence' => 1, 'metadata' => [
                'talk_speaker' => ['reviewed' => ['preacher_name' => 'Speaker', 'source' => 'manual']],
                'talk_type' => ['reviewed' => ['value' => 'childrens_talk']],
            ],
        ])->refresh();
        $metadata = $talk->metadata->toArray();
        $metadata['moved_from'] = ['published_sermon_id' => $release->id, 'extraction' => ['candidate_id' => $previous = (string) Str::uuid()]];
        $metadata['publication_candidate_extraction'] = ['candidate_id' => $candidate = (string) Str::uuid()];
        $metadata['talk_replacement_review'] = [
            'id' => (string) Str::uuid(), 'reason' => 'uncertain_speech', 'candidate_id' => $candidate,
            'published_sermon_id' => $release->id, 'previous_candidate_id' => $previous,
            'classification_signature' => $talk->classificationSignature(), 'media_signature' => $talk->mediaSignature(),
        ];
        $talk->update(['metadata' => $metadata]);
        $this->assertNotNull(TalkReplacementApproval::pendingReview($talk->refresh()));

        $this->browse(function (Browser $browser) use ($service, $talk, $metadata): void {
            $browser->resize(390, 844)->loginAs(User::factory()->crockenhillAdmin()->create())
                ->visit("/admin/services/{$service->id}")->waitForText('Keep published recording')
                ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
                ->click('h3');
            foreach (['Published', 'Proposed'] as $label) {
                foreach (['audio', 'video'] as $kind) {
                    $player = "document.querySelector('{$kind}[aria-label=\"{$label} recording {$kind}\"]')";
                    $browser->script("{$player}.play()");
                    $browser->waitUntil("{$player}.currentTime > 0")->script("{$player}.currentTime = 5");
                    $browser->waitUntil("{$player}.currentTime >= 5 && !{$player}.seeking")->script("{$player}.pause()");
                }
            }
            $metadata['talk_replacement_review']['id'] = (string) Str::uuid();
            $talk->update(['metadata' => $metadata]);
            $browser->press('Replace published recording')->waitForText('This question has changed')
                ->resize(1440, 900)->assertSee('Keep published recording')
                ->press('Keep published recording')->waitUntilMissingText('Keep published recording');
        });
        $this->assertSame($candidate, $talk->refresh()->metadata->raw['kept_talk_release']['candidate_id']);
        $this->assertSame($old, $release->refresh()->audio_file_path);
    }

    #[Test]
    public function confirming_separate_talks_answers_the_group_once_on_mobile(): void
    {
        $service = ChurchService::factory()->create();
        $log = MediaProcessingLog::factory()->livestream()->completed()->create(['church_service_id' => $service->id]);
        $talks = [];
        foreach ([1, 2, 3] as $order) {
            $talk = $order !== 2;
            $part = ServiceSection::factory()->create([
                'media_processing_log_id' => $log->id, 'section_order' => $order,
                'section_type' => $talk ? ServiceSectionType::ShortTalk : ServiceSectionType::Prayer,
                'start_time' => $order * 100, 'end_time' => $order * 100 + 80,
                'needs_manual_review' => $talk, 'confidence' => 1,
                'metadata' => ['review_flags' => $talk ? ['structure_talk_interrupted'] : []],
            ]);
            if ($talk) {
                $talks[] = $part;
            }
        }
        $this->browse(function (Browser $browser) use ($service): void {
            $browser->resize(390, 844)->loginAs(User::factory()->crockenhillAdmin()->create())
                ->visit("/admin/services/{$service->id}")
                ->waitForText('Are these two talks separate?')
                ->press('Yes, they’re separate talks')
                ->waitUntilMissingText('Are these two talks separate?');
        });
        foreach ($talks as $talk) {
            $this->assertNotContains('structure_talk_interrupted', $talk->refresh()->metadata->reviewFlags);
        }
    }

    #[Test]
    public function a_negative_answer_opens_the_details_without_confirming_the_clip(): void
    {
        [$service, $section] = $this->talkAwaitingCheck();
        $section->update(['metadata' => ['review_flags' => ['structure_talk_fragment']]]);
        $this->browse(function (Browser $browser) use ($service, $section): void {
            $browser->resize(390, 844)->loginAs(User::factory()->crockenhillAdmin()->create())
                ->visit("/admin/services/{$service->id}")
                ->waitFor("@change-section-{$section->id}")
                ->click("@change-section-{$section->id}")
                ->waitFor('details[open] > summary:focus')
                ->assertSee('What happened?');
        });
        $this->assertTrue($section->refresh()->needs_manual_review);
    }

    #[Test]
    public function a_talk_check_plays_from_twenty_seconds_before_the_talk_and_stops_after_its_opening(): void
    {
        [$service, $section] = $this->talkAwaitingCheck();
        $panel = "[data-section-check-previews=\"{$section->id}\"]";
        $audio = "document.querySelector('{$panel} audio')";

        $this->browse(function (Browser $browser) use ($service, $panel, $audio): void {
            $browser->resize(390, 844)->loginAs(User::factory()->crockenhillAdmin()->create())
                ->visit("/admin/services/{$service->id}")
                ->waitFor("{$panel} [data-ensemble-play=\"opening\"]")
                ->assertSeeIn($panel, 'Its introduction and opening words')
                ->assertSeeIn($panel, 'I am going to hand over to Laurie.')
                ->click("{$panel} [data-ensemble-play=\"opening\"]")
                ->waitUntil("!{$audio}.paused && {$audio}.currentTime >= 580 && {$audio}.currentTime < 584");
            // Near the preview's end (10:45, 45 seconds into the talk), playback stops on its own.
            $browser->script("{$audio}.currentTime = 642");
            $browser->waitUntil("{$audio}.paused && {$audio}.currentTime >= 644.5 && {$audio}.currentTime < 646.5", 15)
                ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
        });
    }

    /**
     * 692, 17 December: moving a check's position slider counted as editing the section, so the
     * panel hid Approve and asked to "Save and confirm details", which never publishes.
     */
    #[Test]
    public function moving_a_checks_position_slider_is_not_an_edit_to_the_section(): void
    {
        [$service, $section] = $this->talkAwaitingCheck();
        $panel = "[data-section-check-previews=\"{$section->id}\"]";

        $this->browse(function (Browser $browser) use ($service, $panel): void {
            $browser->resize(390, 844)->loginAs(User::factory()->crockenhillAdmin()->create())
                ->visit("/admin/services/{$service->id}")
                ->waitFor("{$panel} input[type=range]");
            $browser->script("const slider = document.querySelector('{$panel} input[type=range]'); slider.value = 620;"
                ."slider.dispatchEvent(new Event('input', {bubbles: true})); slider.dispatchEvent(new Event('change', {bubbles: true}));");
            $browser->pause(300)->assertDontSee('Save your changes to confirm the updated details.');
        });
    }

    /** A held song's No answer opens its timing, where the start or end is set. */
    #[Test]
    public function a_held_songs_no_answer_opens_its_timing(): void
    {
        $service = ChurchService::factory()->create();
        $log = MediaProcessingLog::factory()->livestream()->completed()->create(['church_service_id' => $service->id]);
        $song = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'title' => 'Who has held the oceans',
            'start_time' => 258.0,
            'end_time' => 420.0,
            'extracted_video_path' => 'sermons/sections/dusk-song.mp4',
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'metadata' => ['song_publication_review' => ['decision' => 'review',
                'reasons' => [['kind' => 'song_possible_quiet_introduction', 'detail' => 'A quiet introduction may be left out.']]]],
        ]);

        $this->browse(function (Browser $browser) use ($service, $song): void {
            $browser->resize(390, 844)->loginAs(User::factory()->crockenhillAdmin()->create())
                ->visit("/admin/services/{$service->id}")
                ->waitForText('Is it silent before the singing starts?')
                ->assertSee('Yes, it’s silent: publish it')
                ->script("document.querySelector('[data-song-question=\"{$song->id}\"]').scrollIntoView({ block: 'start' })");
            $browser->assertScript(<<<JS
                    (() => {
                        const question = document.querySelector('[data-song-question="{$song->id}"]').getBoundingClientRect();
                        const no = document.querySelector('[dusk="adjust-song-{$song->id}"]').getBoundingClientRect();
                        return question.top >= 0 && no.bottom <= window.innerHeight;
                    })()
                    JS)
                ->assertScript("document.querySelector('details[x-ref=details]').open", false)
                ->click("@adjust-song-{$song->id}")
                ->waitUntil("document.querySelector('details[x-ref=details]').open")
                ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
        });
    }

    /** Choosing a transcript line sets the time: a start at the line, an end just before the next words. */
    #[Test]
    public function choosing_a_transcript_line_sets_the_edge_time(): void
    {
        [$service, $section] = $this->talkAwaitingCheck();

        $this->browse(function (Browser $browser) use ($service, $section): void {
            $browser->resize(390, 844)->loginAs(User::factory()->crockenhillAdmin()->create())
                ->visit("/admin/services/{$service->id}")
                ->waitForText('Change details or timing')
                ->script("document.querySelector('details[x-ref=details]').open = true");
            $browser->waitFor("@output-edge-time-{$section->id}-start")
                ->within("[aria-label='Transcript around the start']", fn (Browser $lines) => $lines->press('Good morning everyone.'))
                ->waitUntil("document.querySelector('[dusk=\"output-edge-time-{$section->id}-start\"]').value === '10:00'")
                ->within("[aria-label='Transcript around the end']", fn (Browser $lines) => $lines->press('And that is our news.'))
                ->waitUntil("document.querySelector('[dusk=\"output-edge-time-{$section->id}-end\"]').value === '11:21.5'");
        });
    }

    /**
     * A talk awaiting review in a service whose archived audio and transcript the check plays.
     *
     * @return array{0: ChurchService, 1: ServiceSection}
     */
    private function talkAwaitingCheck(): array
    {
        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.transcript_disk' => 'local',
            'media-processing.storage.service_artifact_disk' => 'public',
        ]);
        $service = ChurchService::factory()->create();
        $log = MediaProcessingLog::factory()->livestream()->completed()->create(['church_service_id' => $service->id]);

        $transcriptPath = 'temp/service_transcript_'.$log->processing_id.'.json';
        Storage::disk('local')->put($transcriptPath, (string) json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 584.0, 'end' => 590.0, 'text' => 'I am going to hand over to Laurie.'],
            ['start' => 600.0, 'end' => 610.0, 'text' => 'Good morning everyone.'],
            ['start' => 668.0, 'end' => 674.0, 'text' => 'And that is our news.'],
            ['start' => 681.5, 'end' => 684.0, 'text' => 'Let us pray.'],
        ], 700.0, ChurchServiceTranscript::SOURCE_MOCK)));
        $this->localFiles[] = $transcriptPath;

        // Eleven and a half minutes of silent 8 kHz PCM, archived as the run's service audio.
        $audioPath = 'service-audio/dusk-'.$log->processing_id.'.wav';
        $bytes = 8000 * 690;
        Storage::disk('public')->put($audioPath, 'RIFF'.pack('V', $bytes + 36).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8)
            .'data'.pack('V', $bytes).str_repeat(chr(128), $bytes));
        $this->publicFiles[] = $audioPath;

        $log->forceFill(['processing_metadata' => [
            'service_transcript_path' => $transcriptPath,
            'service_artifacts' => [['kind' => 'audio', 'disk' => 'public', 'path' => $audioPath]],
        ]])->save();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'title' => 'Mission update',
            'start_time' => 600.0,
            'end_time' => 680.0,
            'needs_manual_review' => true,
        ]);

        return [$service, $section];
    }
}
