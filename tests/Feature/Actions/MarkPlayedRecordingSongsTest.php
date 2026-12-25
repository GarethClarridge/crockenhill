<?php

declare(strict_types=1);

namespace Tests\Feature\Actions;

use App\Actions\MarkPlayedRecordingSongs;
use App\Enums\ServiceSectionType;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\ServiceSectionAudioFingerprint;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Support\PlayedRecordingPartners;
use App\Support\ServiceArtifactDisk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\SyntheticLoudness;
use Tests\TestCase;

class MarkPlayedRecordingSongsTest extends TestCase
{
    use RefreshDatabase;

    private int $runs = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(ServiceArtifactDisk::for('temp/rms-0.log'));
    }

    /**
     * The filler playlist of 2022-24 (sections 2637 and 3345, register S18): the same recording of
     * Praise My Soul played in two services, cut at slightly different edges.
     */
    #[Test]
    public function it_marks_both_song_sections_of_two_services_that_play_the_same_recording(): void
    {
        $recording = SyntheticLoudness::recording(1, 170);
        $earlier = $this->service([[100.0, $recording]]);
        $later = $this->service([[50.0, substr($recording, 20).SyntheticLoudness::recording(2, 5)], [400.0, SyntheticLoudness::recording(3, 180)]]);

        $mark = app(MarkPlayedRecordingSongs::class);
        $mark($earlier['run']);
        $result = $mark($later['run']);

        [$first] = $earlier['sections'];
        [$replayed, $sung] = $later['sections'];

        $this->assertSame([$replayed->id => [$first->id]], $result['marked']);
        $this->assertSame([PlayedRecordingPartners::key($first)], $replayed->fresh()->playedRecordingPartnerKeys());
        $this->assertSame([PlayedRecordingPartners::key($replayed)], $first->fresh()->playedRecordingPartnerKeys());
        $this->assertTrue($first->fresh()->isPlayedRecording());
        $this->assertFalse($sung->fresh()->isPlayedRecording());
        $this->assertSame(3, ServiceSectionAudioFingerprint::query()->count());
    }

    /** A marked section makes no clip, so a clip question it carried goes when it is marked. */
    #[Test]
    public function it_settles_the_clip_questions_of_a_section_it_marks(): void
    {
        $recording = SyntheticLoudness::recording(12, 170);
        $earlier = $this->service([[100.0, $recording]]);
        $later = $this->service([[100.0, $recording]]);
        $later['sections'][0]->forceFill(['needs_manual_review' => true, 'metadata' => [
            'review_flags' => [ServiceStructureValidator::FLAG_LOW_CONFIDENCE],
        ]])->save();

        $mark = app(MarkPlayedRecordingSongs::class);
        $mark($earlier['run']);
        $mark($later['run']);

        $section = $later['sections'][0]->fresh();
        $this->assertTrue($section->isPlayedRecording());
        $this->assertSame([], $section->metadata->toArray()['review_flags']);
        $this->assertFalse($section->needs_manual_review);
    }

    /** Section 4354 and 4356 (2020-12-20): one recording of All Creatures played twice in a service. */
    #[Test]
    public function it_marks_a_recording_played_twice_in_one_service(): void
    {
        $recording = SyntheticLoudness::recording(4, 160);
        $run = $this->service([[100.0, $recording], [500.0, $recording]]);

        app(MarkPlayedRecordingSongs::class)($run['run']);

        [$first, $second] = $run['sections'];
        $this->assertSame([PlayedRecordingPartners::key($second)], $first->fresh()->playedRecordingPartnerKeys());
        $this->assertSame([PlayedRecordingPartners::key($first)], $second->fresh()->playedRecordingPartnerKeys());
    }

    /** Runs 1378 and 890 (2026-06-14): one service processed twice is the same audio, not a played recording. */
    #[Test]
    public function it_does_not_mark_two_runs_of_one_service(): void
    {
        $recording = SyntheticLoudness::recording(5, 170);
        $service = ChurchService::factory()->create();
        $first = $this->service([[100.0, $recording]], $service);
        $second = $this->service([[100.0, $recording]], $service);

        $mark = app(MarkPlayedRecordingSongs::class);
        $mark($first['run']);
        $mark($second['run']);

        $this->assertFalse($first['sections'][0]->fresh()->isPlayedRecording());
        $this->assertFalse($second['sections'][0]->fresh()->isPlayedRecording());
    }

    /** Runs 1249 and 1248: a superseded run's copy of a service is not a partner. */
    #[Test]
    public function it_does_not_mark_against_a_superseded_run(): void
    {
        $recording = SyntheticLoudness::recording(6, 170);
        $current = $this->service([[100.0, $recording]]);
        $superseded = $this->service([[100.0, $recording]]);
        $superseded['run']->forceFill(['superseded_by_processing_log_id' => $current['run']->id])->save();

        $mark = app(MarkPlayedRecordingSongs::class);
        $mark($superseded['run']);
        $mark($current['run']);

        $this->assertFalse($current['sections'][0]->fresh()->isPlayedRecording());
        $this->assertFalse($superseded['sections'][0]->fresh()->isPlayedRecording());
    }

    /**
     * Derived, not a verdict: when re-detection moves a section's edges off the recording, the
     * marker comes off both sides.
     */
    #[Test]
    public function it_lifts_the_mark_from_both_sides_once_the_sections_no_longer_match(): void
    {
        $recording = SyntheticLoudness::recording(7, 170);
        $earlier = $this->service([[100.0, $recording]]);
        $later = $this->service([[100.0, $recording], [400.0, SyntheticLoudness::recording(8, 170)]]);

        $mark = app(MarkPlayedRecordingSongs::class);
        $mark($earlier['run']);
        $mark($later['run']);
        $this->assertTrue($earlier['sections'][0]->fresh()->isPlayedRecording());

        [$moved] = $later['sections'];
        $moved->forceFill(['start_time' => 400.0, 'end_time' => 570.0])->save();
        $mark($later['run']->fresh());

        $this->assertFalse($moved->fresh()->isPlayedRecording());
        $this->assertFalse($earlier['sections'][0]->fresh()->isPlayedRecording());
    }

    #[Test]
    public function it_remeasures_a_replaced_rms_log_at_the_same_path(): void
    {
        $recording = SyntheticLoudness::recording(7, 170);
        $earlier = $this->service([[100.0, $recording]]);
        $later = $this->service([[100.0, $recording]]);
        $replacement = $this->service([[100.0, SyntheticLoudness::recording(8, 170)]]);
        $mark = app(MarkPlayedRecordingSongs::class);
        $mark($earlier['run']);
        $mark($later['run']);
        $this->assertTrue($later['sections'][0]->fresh()->isPlayedRecording());

        $path = $later['run']->rms_log_path;
        Storage::disk(ServiceArtifactDisk::for($path))->put($path, $replacement['run']->storedRmsLogContents());
        $mark($later['run']->fresh());

        $this->assertFalse($later['sections'][0]->fresh()->isPlayedRecording());
        $this->assertFalse($earlier['sections'][0]->fresh()->isPlayedRecording());
    }

    /** A partner deleted by another run's re-detection no longer marks the section it matched. */
    #[Test]
    public function it_drops_a_partner_that_no_longer_exists(): void
    {
        $recording = SyntheticLoudness::recording(9, 170);
        $earlier = $this->service([[100.0, $recording]]);
        $later = $this->service([[100.0, $recording]]);

        $mark = app(MarkPlayedRecordingSongs::class);
        $mark($earlier['run']);
        $mark($later['run']);
        $later['sections'][0]->delete();

        $mark($this->service([[100.0, SyntheticLoudness::recording(10, 170)]])['run']);

        $this->assertFalse($earlier['sections'][0]->fresh()->isPlayedRecording());
    }

    #[Test]
    public function it_leaves_a_run_without_an_rms_log_unmarked(): void
    {
        $run = $this->service([[100.0, SyntheticLoudness::recording(11, 170)]]);
        $run['run']->forceFill(['rms_log_path' => null])->save();

        $this->assertSame(['marked' => []], app(MarkPlayedRecordingSongs::class)($run['run']->fresh()));
        $this->assertSame(0, ServiceSectionAudioFingerprint::query()->count());
    }

    /**
     * A run whose RMS log holds each envelope at its start time, one frame per 100 ms, and a song
     * section over each.
     *
     * @param  list<array{0: float, 1: string}>  $songs  [start seconds, envelope]
     * @return array{run: MediaProcessingLog, sections: list<ServiceSection>}
     */
    private function service(array $songs, ?ChurchService $service = null): array
    {
        $path = 'temp/rms-'.$this->runs++.'.log';
        $levels = [];

        foreach ($songs as [$start, $envelope]) {
            foreach (str_split($envelope) as $i => $byte) {
                $levels[(int) round($start * 10) + $i] = ord($byte) / 2.8 - 90;
            }
        }

        $last = max(array_keys($levels)) + 50;
        $log = '';
        for ($window = 0; $window <= $last; $window++) {
            $log .= sprintf("frame:%d pts:%d pts_time:%.1f\nlavfi.astats.Overall.RMS_level=%s\n", $window, $window * 800, $window / 10, isset($levels[$window]) ? sprintf('%.4f', $levels[$window]) : '-70');
        }

        Storage::disk(ServiceArtifactDisk::for($path))->put($path, $log);

        $run = MediaProcessingLog::factory()->livestream()->create([
            'rms_log_path' => $path,
            'church_service_id' => ($service ?? ChurchService::factory()->create())->id,
        ]);

        $sections = [];
        foreach ($songs as $order => [$start, $envelope]) {
            $sections[] = ServiceSection::factory()->create([
                'media_processing_log_id' => $run->id,
                'section_type' => ServiceSectionType::Song,
                'section_order' => $order + 1,
                'start_time' => $start,
                'end_time' => $start + strlen($envelope) / 10,
                'duration' => strlen($envelope) / 10,
            ]);
        }

        return ['run' => $run, 'sections' => $sections];
    }
}
