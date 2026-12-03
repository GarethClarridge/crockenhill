<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\PreacherSource;
use App\Enums\ServiceSectionType;
use App\Models\Preacher;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\SpeakerEmbedding;
use App\Models\SpeakerNameExtraction;
use App\Models\SpeakerNameMention;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `speakers:name`: the read-only preview and measurement of the naming rule
 * (video plan §4.1f W12 steps 5–6).
 */
class NameSpeakersCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $report;

    /** @var list<string> */
    private array $undo = [];

    protected function setUp(): void
    {
        parent::setUp();

        $directory = storage_path('framework/testing');
        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }
        $this->report = $directory.'/name-speakers-'.uniqid().'.json';
    }

    protected function tearDown(): void
    {
        if (is_file($this->report)) {
            unlink($this->report);
        }
        foreach ($this->undo as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    #[Test]
    public function the_preview_tallies_verdicts_over_unnamed_sermons_and_writes_nothing(): void
    {
        $brian = Preacher::factory()->create();
        $this->recording($brian, [1.0, 0.0], '2010-01-03', PreacherSource::Id3);

        $named = $this->unnamed('2024-05-12', 'morning', [0.99, 0.141]);
        $this->mention('2024-05-12', 'morning', $brian->id);
        $proposed = $this->unnamed('2024-05-19', 'morning', [0.99, 0.141]);
        $waiting = $this->unnamed('2024-05-26', 'morning', [0.0, 1.0]);

        $this->artisan('speakers:name', ['--json' => $this->report])->assertSuccessful();

        $report = $this->report();
        $this->assertSame(1, $report['outcomes']['named']);
        $this->assertSame(1, $report['outcomes']['proposal']);
        $this->assertSame(1, $report['outcomes']['waits']);
        $this->assertSame(3, $report['recordings']);

        foreach ([$named, $proposed, $waiting] as $sermon) {
            $fresh = $sermon->fresh();
            $this->assertNull($fresh->preacher_id);
            $this->assertSame(PreacherSource::Default, $fresh->preacher_source);
        }
    }

    #[Test]
    public function detail_lists_each_recordings_verdict_with_its_evidence(): void
    {
        $brian = Preacher::factory()->create();
        $this->recording($brian, [1.0, 0.0], '2010-01-03', PreacherSource::Id3);
        $named = $this->unnamed('2024-05-12', 'morning', [0.99, 0.141]);
        $this->mention('2024-05-12', 'morning', $brian->id);

        $this->artisan('speakers:name', ['--detail' => true, '--json' => $this->report])->assertSuccessful();

        $row = $this->report()['verdicts'][0];
        $this->assertSame($named->id, $row['sermon_id']);
        $this->assertSame('named', $row['outcome']);
        $this->assertSame($brian->id, $row['preacher_id']);
        $this->assertEqualsWithDelta(0.99, $row['voice_similarity'], 0.01);
        $this->assertSame([$brian->id], $row['written_preacher_ids']);
    }

    #[Test]
    public function the_report_omits_verdict_rows_unless_asked(): void
    {
        $this->unnamed('2024-05-12', 'morning', [1.0, 0.0]);

        $this->artisan('speakers:name', ['--json' => $this->report])->assertSuccessful();

        $this->assertArrayNotHasKey('verdicts', $this->report());
    }

    // ── Applying named verdicts ──────────────────────────────────────────────

    #[Test]
    public function apply_writes_a_named_verdict_as_an_automatic_name(): void
    {
        $brian = Preacher::factory()->create(['name' => 'Brian Hassler']);
        $this->recording($brian, [1.0, 0.0], '2010-01-03', PreacherSource::Id3);
        $named = $this->unnamed('2024-05-12', 'morning', [0.99, 0.141]);
        $this->mention('2024-05-12', 'morning', $brian->id);
        $undo = $this->undoPath();

        $this->artisan('speakers:name', ['--apply' => true, '--undo' => $undo, '--json' => $this->report])->assertSuccessful();

        $fresh = $named->fresh();
        $this->assertSame($brian->id, $fresh->preacher_id);
        $this->assertSame('Brian Hassler', $fresh->preacher);
        $this->assertSame(PreacherSource::SpeakerModel, $fresh->preacher_source);
        $this->assertFalse($fresh->needs_preacher_review);
        $this->assertEqualsWithDelta(0.99, (float) $fresh->preacher_confidence, 0.01);
        $this->assertSame(1, $this->report()['applied']);
    }

    /**
     * Automatic names are never reference: the library trusts only names a tag or a person gave.
     */
    #[Test]
    public function an_automatic_name_never_joins_the_voice_library(): void
    {
        $brian = Preacher::factory()->create(['name' => 'Brian Hassler']);
        $this->recording($brian, [1.0, 0.0], '2010-01-03', PreacherSource::Id3);
        $this->unnamed('2024-05-12', 'morning', [0.99, 0.141]);
        $this->mention('2024-05-12', 'morning', $brian->id);

        $this->artisan('speakers:name', ['--apply' => true, '--undo' => $this->undoPath()])->assertSuccessful();
        $this->artisan('speakers:name', ['--measure' => true, '--json' => $this->report])->assertSuccessful();

        $this->assertSame(1, $this->report()['recordings']);
    }

    #[Test]
    public function apply_never_touches_a_name_a_person_or_a_tag_gave(): void
    {
        $brian = Preacher::factory()->create(['name' => 'Brian Hassler']);
        $other = Preacher::factory()->create(['name' => 'Someone Else']);
        $this->recording($brian, [1.0, 0.0], '2010-01-03', PreacherSource::Id3);
        $confirmed = $this->recording($other, [0.99, 0.141], '2024-05-12', PreacherSource::Manual);
        $this->mention('2024-05-12', 'morning', $brian->id);

        $this->artisan('speakers:name', ['--apply' => true, '--undo' => $this->undoPath()])->assertSuccessful();

        $this->assertSame($other->id, $confirmed->fresh()->preacher_id);
        $this->assertSame(PreacherSource::Manual, $confirmed->fresh()->preacher_source);
    }

    #[Test]
    public function apply_leaves_recommendations_and_waiting_recordings_unnamed(): void
    {
        $brian = Preacher::factory()->create(['name' => 'Brian Hassler']);
        $this->recording($brian, [1.0, 0.0], '2010-01-03', PreacherSource::Id3);
        $weak = $this->unnamed('2024-05-12', 'morning', [0.0, 1.0]);

        $this->artisan('speakers:name', ['--apply' => true, '--undo' => $this->undoPath()])->assertSuccessful();

        $this->assertNull($weak->fresh()->preacher_id);
        $this->assertSame(PreacherSource::Default, $weak->fresh()->preacher_source);
    }

    #[Test]
    public function apply_saves_what_it_replaced_so_it_can_be_undone(): void
    {
        $brian = Preacher::factory()->create(['name' => 'Brian Hassler']);
        $this->recording($brian, [1.0, 0.0], '2010-01-03', PreacherSource::Id3);
        $named = $this->unnamed('2024-05-12', 'morning', [0.99, 0.141]);
        $this->mention('2024-05-12', 'morning', $brian->id);
        $undo = $this->undoPath();

        $this->artisan('speakers:name', ['--apply' => true, '--undo' => $undo])->assertSuccessful();

        $saved = json_decode((string) file_get_contents($undo), true);
        $this->assertSame($named->id, $saved[0]['id']);
        $this->assertSame('default', $saved[0]['preacher_source']);
        $this->assertNull($saved[0]['preacher_id']);
    }

    #[Test]
    public function apply_refuses_to_run_without_an_undo_file_or_alongside_measure(): void
    {
        $this->artisan('speakers:name', ['--apply' => true])->assertFailed();
        $this->artisan('speakers:name', ['--apply' => true, '--measure' => true, '--undo' => $this->undoPath()])->assertFailed();
    }

    #[Test]
    public function apply_can_be_limited_to_chosen_sermons(): void
    {
        $brian = Preacher::factory()->create(['name' => 'Brian Hassler']);
        $this->recording($brian, [1.0, 0.0], '2010-01-03', PreacherSource::Id3);
        $first = $this->unnamed('2024-05-12', 'morning', [0.99, 0.141]);
        $second = $this->unnamed('2024-05-19', 'morning', [0.99, 0.141]);
        $this->mention('2024-05-12', 'morning', $brian->id);
        $this->mention('2024-05-19', 'morning', $brian->id);

        $this->artisan('speakers:name', ['--apply' => true, '--undo' => $this->undoPath(), '--sermon' => [$first->id]])->assertSuccessful();

        $this->assertSame($brian->id, $first->fresh()->preacher_id);
        $this->assertNull($second->fresh()->preacher_id);
    }

    #[Test]
    public function the_preview_ignores_confirmed_sermons(): void
    {
        $brian = Preacher::factory()->create();
        $this->recording($brian, [1.0, 0.0], '2010-01-03', PreacherSource::Id3);

        $this->artisan('speakers:name', ['--json' => $this->report])->assertSuccessful();

        $this->assertSame(0, $this->report()['recordings']);
    }

    #[Test]
    public function measure_scores_each_confirmed_recording_against_its_own_name(): void
    {
        $brian = Preacher::factory()->create();
        $ann = Preacher::factory()->create();
        // Two Brian recordings on different days: each is found by the other.
        $this->recording($brian, [1.0, 0.0], '2010-01-03', PreacherSource::Id3);
        $this->recording($brian, [0.99, 0.141], '2010-01-10', PreacherSource::Id3);
        // A tagged-Ann recording that sounds like Brian, with a written name saying Ann: a conflict.
        $mistagged = $this->recording($ann, [0.9, 0.436], '2010-01-17', PreacherSource::Id3);
        $this->mention('2010-01-17', 'morning', $ann->id);

        $this->artisan('speakers:name', ['--measure' => true, '--json' => $this->report])->assertSuccessful();

        $report = $this->report();
        $this->assertSame(3, $report['recordings']);
        $this->assertSame(1, $report['outcomes']['conflict']);
        $this->assertSame(2, $report['voice_top1']['correct']);
        $this->assertSame(3, $report['voice_top1']['n']);
        $this->assertSame($mistagged->id, $report['conflicts'][0]['sermon_id']);
    }

    #[Test]
    public function measure_counts_a_wrong_name_separately_from_a_proposal(): void
    {
        $brian = Preacher::factory()->create();
        $ann = Preacher::factory()->create();
        $this->recording($brian, [1.0, 0.0], '2010-01-03', PreacherSource::Id3);
        $this->recording($brian, [1.0, 0.0], '2010-01-10', PreacherSource::Id3);
        // Tagged Ann, a written name says Brian, and the voice says Brian: named Brian, wrongly.
        $this->recording($ann, [1.0, 0.0], '2010-01-17', PreacherSource::Id3);
        $this->mention('2010-01-17', 'morning', $brian->id);

        $this->artisan('speakers:name', ['--measure' => true, '--json' => $this->report])->assertSuccessful();

        $report = $this->report();
        $this->assertSame(1, $report['named']['wrong']);
        $this->assertSame(0, $report['named']['correct']);
    }

    /**
     * The evidence for the voice-alone bar: how right is the voice when it would name a common
     * speaker, and how often would a speaker the library has never heard be named as one.
     */
    #[Test]
    public function measure_reports_precision_and_open_set_false_names_for_each_bar(): void
    {
        config(['media-processing.speaker_identification.naming.voice_alone_min_recordings' => 3]);
        $ann = Preacher::factory()->create();
        $bob = Preacher::factory()->create();
        $carl = Preacher::factory()->create();
        foreach (['2010-02-07', '2010-02-14', '2010-02-21', '2010-02-28'] as $date) {
            $this->recording($ann, [1.0, 0.0], $date, PreacherSource::Id3);
        }
        $this->recording($bob, [0.0, 1.0], '2010-03-07', PreacherSource::Id3);
        // Close enough to Ann at 0.80, and Ann's own recordings still stand 0.15 clear of Carl.
        $this->recording($carl, [0.82, 0.572], '2010-03-14', PreacherSource::Id3);

        $this->artisan('speakers:name', ['--measure' => true, '--json' => $this->report])->assertSuccessful();

        $at = $this->report()['voice_alone']['bars']['0.80'];
        $this->assertSame(5, $at['named']);
        $this->assertSame(4, $at['correct']);
        $this->assertSame(1, $at['wrong']);
        $this->assertSame(2, $at['open_set_n']);
        $this->assertSame(1, $at['open_set_false']);
        $this->assertSame(3, $this->report()['voice_alone']['min_recordings']);
    }

    #[Test]
    public function measure_scores_the_bars_with_the_lead_the_naming_rule_requires(): void
    {
        config(['media-processing.speaker_identification.naming.voice_alone_min_recordings' => 1]);
        $ann = Preacher::factory()->create();
        $carl = Preacher::factory()->create();
        $this->recording($ann, [1.0, 0.0], '2010-02-07', PreacherSource::Id3);
        $this->recording($ann, [1.0, 0.0], '2010-02-14', PreacherSource::Id3);
        // Carl sounds almost exactly like Ann, so no voice is clearly ahead for either Ann recording.
        $this->recording($carl, [1.0, 0.02], '2010-02-21', PreacherSource::Id3);

        $this->artisan('speakers:name', ['--measure' => true, '--from' => '2010-02-07', '--json' => $this->report])->assertSuccessful();

        $this->assertSame(1, $this->report()['voice_alone']['bars']['0.90']['named']);
    }

    #[Test]
    public function measure_does_not_count_a_recording_toward_its_own_speakers_total(): void
    {
        config(['media-processing.speaker_identification.naming.voice_alone_min_recordings' => 2]);
        $ann = Preacher::factory()->create();
        $this->recording($ann, [1.0, 0.0], '2010-02-07', PreacherSource::Id3);
        $this->recording($ann, [1.0, 0.0], '2010-02-14', PreacherSource::Id3);

        $this->artisan('speakers:name', ['--measure' => true, '--json' => $this->report])->assertSuccessful();

        $this->assertSame(0, $this->report()['voice_alone']['bars']['0.90']['named']);
    }

    #[Test]
    public function measure_leaves_a_mostly_silent_recording_without_voice_evidence_in_the_bars(): void
    {
        config(['media-processing.speaker_identification.naming.voice_alone_min_recordings' => 1]);
        $ann = Preacher::factory()->create();
        $this->recording($ann, [1.0, 0.0], '2010-02-07', PreacherSource::Id3);
        $silent = $this->recording($ann, [1.0, 0.0], '2010-02-14', PreacherSource::Id3);
        SpeakerEmbedding::query()->where('sermon_id', $silent->id)->update(['audible_share' => 0.2]);

        $this->artisan('speakers:name', ['--measure' => true, '--json' => $this->report])->assertSuccessful();

        // Only the audible recording can be scored, and its silent partner is no reference.
        $this->assertSame(0, $this->report()['voice_alone']['bars']['0.90']['named']);
    }

    /**
     * A talk is often given by someone the library has never heard, so the rule is asked what it
     * would say with the confirmed speaker taken out of the library.
     */
    #[Test]
    public function measure_reports_how_often_a_talk_speaker_missing_from_the_library_is_named(): void
    {
        config(['media-processing.speaker_identification.naming.voice_alone_min_recordings' => 2]);
        $ann = Preacher::factory()->create();
        $dora = Preacher::factory()->create();
        foreach (['2010-02-07', '2010-02-14', '2010-02-21'] as $date) {
            $this->recording($ann, [1.0, 0.0], $date, PreacherSource::Id3);
        }
        // Confirmed by hand as Dora, who preaches no sermon but sounds like Ann.
        $section = ServiceSection::factory()->create([
            'section_type' => ServiceSectionType::ShortTalk,
            'metadata' => ['talk_speaker' => ['reviewed' => ['preacher_id' => $dora->id, 'source' => 'manual']]],
        ]);
        SpeakerEmbedding::factory()->create(['sermon_id' => null, 'service_section_id' => $section->id, 'embedding' => [1.0, 0.02]]);

        $this->artisan('speakers:name', ['--measure' => true, '--json' => $this->report])->assertSuccessful();

        $talks = $this->report()['talks'];
        $this->assertSame(1, $talks['confirmed']);
        $this->assertSame(['correct' => 0, 'wrong' => 1], $talks['named']);
        $this->assertSame(1, $talks['open_set_n']);
        $this->assertSame(1, $talks['open_set_false']);
    }

    /**
     * The bar matters for recordings with no ID3 name, so it can be scored on those alone while the
     * whole library still serves as reference.
     */
    #[Test]
    public function measure_can_score_only_recordings_from_a_date_on_while_the_library_stays_whole(): void
    {
        config(['media-processing.speaker_identification.naming.voice_alone_min_recordings' => 3]);
        $ann = Preacher::factory()->create();
        $carl = Preacher::factory()->create();
        foreach (['2010-02-07', '2010-02-14', '2010-02-21', '2010-02-28'] as $date) {
            $this->recording($ann, [1.0, 0.0], $date, PreacherSource::Id3);
        }
        $this->recording($carl, [1.0, 0.02], '2024-03-10', PreacherSource::Manual);

        $this->artisan('speakers:name', ['--measure' => true, '--from' => '2020-01-01', '--json' => $this->report])->assertSuccessful();

        $report = $this->report();
        $this->assertSame(1, $report['recordings']);
        $at = $report['voice_alone']['bars']['0.90'];
        $this->assertSame(1, $at['named']);
        $this->assertSame(1, $at['wrong']);
        $this->assertSame(1, $at['open_set_n']);
    }

    #[Test]
    public function measure_can_leave_named_recordings_out_of_the_scoring(): void
    {
        config(['media-processing.speaker_identification.naming.voice_alone_min_recordings' => 3]);
        $ann = Preacher::factory()->create();
        $carl = Preacher::factory()->create();
        foreach (['2010-02-07', '2010-02-14', '2010-02-21', '2010-02-28'] as $date) {
            $this->recording($ann, [1.0, 0.0], $date, PreacherSource::Id3);
        }
        $excluded = $this->recording($carl, [1.0, 0.02], '2024-03-10', PreacherSource::Manual);
        $list = dirname($this->report).'/excluded-'.uniqid().'.json';
        file_put_contents($list, json_encode([$excluded->id]));

        $this->artisan('speakers:name', ['--measure' => true, '--from' => '2020-01-01', '--exclude' => $list, '--json' => $this->report])->assertSuccessful();
        unlink($list);

        $this->assertSame(0, $this->report()['recordings']);
    }

    #[Test]
    public function measure_splits_results_by_how_often_the_speaker_is_heard(): void
    {
        $regular = Preacher::factory()->create();
        $visitor = Preacher::factory()->create();
        foreach (range(1, 6) as $week) {
            $this->recording($regular, [1.0, 0.0], sprintf('2010-02-%02d', $week), PreacherSource::Id3);
        }
        $this->recording($visitor, [0.0, 1.0], '2010-03-01', PreacherSource::Id3);

        $this->artisan('speakers:name', ['--measure' => true, '--json' => $this->report])->assertSuccessful();

        $cohorts = $this->report()['cohorts'];
        $this->assertSame(6, $cohorts['regular']['recordings']);
        $this->assertSame(1, $cohorts['visitor']['recordings']);
        $this->assertSame(0, $cohorts['visitor']['voice_top1']['correct']);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function report(): array
    {
        $this->assertFileExists($this->report);

        return json_decode((string) file_get_contents($this->report), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param  list<float>  $vector
     */
    private function recording(Preacher $preacher, array $vector, string $date, PreacherSource $source): Sermon
    {
        $sermon = Sermon::factory()->create([
            'date' => $date,
            'service' => 'morning',
            'preacher_id' => $preacher->id,
            'preacher' => $preacher->name,
            'preacher_source' => $source->value,
        ]);
        SpeakerEmbedding::factory()->create(['sermon_id' => $sermon->id, 'embedding' => $vector]);

        return $sermon;
    }

    /**
     * @param  list<float>  $vector
     */
    private function unnamed(string $date, string $service, array $vector): Sermon
    {
        $sermon = Sermon::factory()->create([
            'date' => $date,
            'service' => $service,
            'preacher_id' => null,
            'preacher_source' => PreacherSource::Default->value,
        ]);
        SpeakerEmbedding::factory()->create(['sermon_id' => $sermon->id, 'embedding' => $vector]);

        return $sermon;
    }

    private function undoPath(): string
    {
        $this->undo[] = $path = dirname($this->report).'/undo-'.uniqid().'.json';

        return $path;
    }

    private function mention(string $date, string $service, int $preacherId): void
    {
        SpeakerNameMention::factory()->create([
            'speaker_name_extraction_id' => SpeakerNameExtraction::factory()->create(['superseded_at' => null])->id,
            'target_date' => $date,
            'target_service' => $service,
            'role' => 'preaching',
            'spoken_name' => (string) Preacher::query()->whereKey($preacherId)->value('name'),
            'resolution' => 'full_name',
            'preacher_id' => $preacherId,
            'candidate_preacher_ids' => [$preacherId],
        ]);
    }
}
