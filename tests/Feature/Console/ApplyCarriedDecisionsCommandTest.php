<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Actions\HoldSectionForContentReview;
use App\Enums\PreacherSource;
use App\Enums\ProcessingStatus;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\User;
use App\Services\ChurchService\OutputEdgeAnswers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Shaped on run 1187: its old recording was the sermon clip alone, and the new one starts some 20 minutes earlier. */
class ApplyCarriedDecisionsCommandTest extends TestCase
{
    use RefreshDatabase;

    private const string ITEM = '2024-01-28-morning';

    private MediaProcessingLog $old;

    private MediaProcessingLog $new;

    private Sermon $sermon;

    private ServiceSection $sermonSection;

    private Preacher $preacher;

    private User $user;

    private string $file;

    /** Kept, because reading Artisan's output empties it. */
    private string $output = '';

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->user = User::factory()->create();
        $this->preacher = Preacher::factory()->create(['name' => 'Mark Drury']);
        $this->sermon = Sermon::factory()->create([
            'preacher' => 'Another Person', 'preacher_id' => null, 'preacher_source' => PreacherSource::SpeakerModel,
            'preacher_confidence' => 0.7, 'needs_preacher_review' => true,
        ]);
        $service = ['extracted_date' => '2024-01-28', 'extracted_service' => 'morning', 'status' => ProcessingStatus::Completed, 'duration' => 3300];
        $this->old = MediaProcessingLog::factory()->create([...$service, 'superseded_at' => now()]);
        $this->new = MediaProcessingLog::factory()->create([...$service, 'sermon_id' => $this->sermon->id]);
        $this->section('song', 200, 400, 'Holy, holy, holy');
        $this->section('short_talk', 700, 1000, 'The keys of the kingdom');
        $this->sermonSection = $this->section('sermon', 1236, 3173, 'What makes a faithful minister?');
        $this->file = tempnam(sys_get_temp_dir(), 'carried');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);

        parent::tearDown();
    }

    #[Test]
    public function a_report_writes_nothing(): void
    {
        $this->decisions($this->everything());

        $this->assertSame(0, $this->runCommand(['--apply' => false]));

        $this->assertStringContainsString('DRY RUN', $this->output);
        $this->assertSame(PreacherSource::SpeakerModel, $this->sermon->refresh()->preacher_source);
        $this->assertSame([], OutputEdgeAnswers::recordsOf($this->sermonSection->refresh()));
    }

    #[Test]
    public function every_decision_is_put_back_and_a_second_run_changes_nothing(): void
    {
        $this->decisions($this->everything());

        $this->assertSame(0, $this->runCommand());

        $sermon = $this->sermon->refresh();
        $this->assertSame(['Mark Drury', $this->preacher->id, PreacherSource::Manual, null, false],
            [$sermon->preacher, $sermon->preacher_id, $sermon->preacher_source, $sermon->preacher_confidence, $sermon->needs_preacher_review]);
        $edge = OutputEdgeAnswers::recordsOf($this->sermonSection->refresh())['start'] ?? [];
        $this->assertSame([1244.966, $this->user->id, 'Carried from run 1187 (12.2)'], [$edge['time'] ?? null, $edge['set_by_user_id'] ?? null, $edge['note'] ?? null]);
        $talk = $this->new->serviceSections()->where('section_type', 'short_talk')->sole();
        $this->assertSame($this->preacher->id, $talk->metadata?->talkSpeaker?->toArray()['reviewed']['preacher_id'] ?? null);
        $song = $this->new->serviceSections()->where('section_type', 'song')->sole();
        $this->assertTrue(HoldSectionForContentReview::isHeld($song->metadata->reviewFlags ?? []));
        $this->assertTrue($song->needs_manual_review);

        $before = [$sermon->updated_at, $this->new->serviceSections()->orderBy('id')->pluck('metadata')->toJson()];
        $this->travel(1)->minutes();
        $this->assertSame(0, $this->runCommand());
        $this->assertStringNotContainsString('| applied', $this->output);
        $this->assertEquals($before, [$sermon->refresh()->updated_at, $this->new->serviceSections()->orderBy('id')->pluck('metadata')->toJson()]);
    }

    #[Test]
    public function a_later_decision_on_the_new_run_is_never_overwritten(): void
    {
        $other = Preacher::factory()->create(['name' => 'Laurie Everest']);
        $this->sermon->update(['preacher' => $other->name, 'preacher_id' => $other->id, 'preacher_source' => PreacherSource::Manual]);
        $this->decisions(['preacher' => ['id' => $this->preacher->id, 'name' => 'Mark Drury']]);

        $this->assertSame(1, $this->runCommand());

        $this->assertStringContainsString('has since been given to Laurie Everest by hand', $this->output);
        $this->assertSame('Laurie Everest', $this->sermon->refresh()->preacher);
    }

    #[Test]
    public function a_decision_whose_item_is_not_on_the_new_run_is_refused(): void
    {
        $this->decisions(['talk_speakers' => [['span' => ['start_time' => 100, 'end_time' => 190], 'preacher_id' => $this->preacher->id, 'name' => 'Mark Drury']],
            'edges' => [['edge' => 'start', 'time' => 9000.0, 'note' => 'On the old clock']]]);

        $this->assertSame(1, $this->runCommand());

        $this->assertStringContainsString('no talk on the new run covers the same stretch', $this->output);
        $this->assertStringContainsString('is outside the recording', $this->output);
        $this->assertSame([], OutputEdgeAnswers::recordsOf($this->sermonSection->refresh()));
    }

    #[Test]
    public function nothing_is_carried_before_the_old_run_is_retired_or_the_new_one_has_finished(): void
    {
        $this->decisions($this->everything());
        $this->new->update(['status' => ProcessingStatus::Processing]);
        $this->assertSame(1, $this->runCommand());
        $this->assertStringContainsString('has 0 completed runs after run', $this->output);

        $this->new->update(['status' => ProcessingStatus::Completed]);
        $this->old->forceFill(['superseded_at' => null])->save();
        $this->assertSame(1, $this->runCommand());
        $this->assertStringContainsString('has not been retired', $this->output);
        $this->assertSame(PreacherSource::SpeakerModel, $this->sermon->refresh()->preacher_source);
    }

    #[Test]
    public function an_earlier_structure_answer_is_only_shown_beside_the_new_sections(): void
    {
        $this->decisions(['structure_answers' => [
            ['span' => ['start_time' => 3200, 'end_time' => 3203], 'type' => 'song', 'absent' => true, 'answer' => 'No song'],
            ['span' => ['start_time' => 1300, 'end_time' => 3173], 'type' => 'sermon', 'absent' => false, 'answer' => 'Version A'],
        ]]);

        $this->assertSame(0, $this->runCommand());

        $this->assertMatchesRegularExpression('/on a song\s+\| already\s+\| No song/', $this->output);
        $this->assertMatchesRegularExpression('/on a sermon\s+\| look\s+\| Version A .*now sermon 1236 to 3173/', $this->output);
    }

    #[Test]
    public function applying_needs_the_person_who_decided(): void
    {
        $this->decisions($this->everything());

        $this->assertSame(1, $this->runCommand(['--user' => null]));

        $this->assertStringContainsString('--apply needs --user', $this->output);
        $this->assertSame(PreacherSource::SpeakerModel, $this->sermon->refresh()->preacher_source);
    }

    #[Test]
    public function a_missing_file_is_an_error_and_not_an_empty_list(): void
    {
        unlink($this->file);

        $this->assertSame(1, $this->runCommand());

        $this->assertStringContainsString('there is no file at', $this->output);
    }

    /** @return array<string, mixed> */
    private function everything(): array
    {
        return [
            'preacher' => ['id' => $this->preacher->id, 'name' => 'Mark Drury'],
            'edges' => [['edge' => 'start', 'time' => 1244.966, 'note' => 'Carried from run 1187 (12.2)']],
            'talk_speakers' => [['span' => ['start_time' => 705, 'end_time' => 990], 'preacher_id' => $this->preacher->id, 'name' => 'Mark Drury']],
            'holds' => [['span' => ['start_time' => 205, 'end_time' => 395], 'type' => 'song', 'reason' => 'Wrong boundaries', 'evidence' => 'heard', 'found_by' => 'source_audio']],
        ];
    }

    /** @param  array<string, mixed>  $decisions */
    private function decisions(array $decisions): void
    {
        file_put_contents($this->file, json_encode([['item_key' => self::ITEM, 'old_run' => $this->old->id, ...$decisions]], JSON_THROW_ON_ERROR));
    }

    /** @param  array<string, mixed>  $options */
    private function runCommand(array $options = []): int
    {
        $exitCode = Artisan::call('historic-import:apply-carried-decisions', ['file' => $this->file, '--user' => $this->user->id, '--apply' => true, ...$options]);
        $this->output = Artisan::output();

        return $exitCode;
    }

    private function section(string $type, float $start, float $end, string $title): ServiceSection
    {
        return ServiceSection::factory()->create([
            'media_processing_log_id' => $this->new->id, 'section_type' => $type, 'title' => $title,
            'start_time' => $start, 'end_time' => $end, 'duration' => $end - $start, 'metadata' => [],
        ]);
    }
}
