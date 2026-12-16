<?php

declare(strict_types=1);

namespace Tests\Feature\Commands;

use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\User;
use App\Services\ChurchService\SectionPublication\AnsweredTalkPublication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReuseEarlierTalkTypeAnswersCommandTest extends TestCase
{
    use RefreshDatabase;

    private const string TRANSCRIPT = '{"cues":[{"start":100,"end":160,"text":"Boys and girls, who has a pet?"}],"duration":300,"source":"sidecar"}';

    private string $answersFile;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('artifacts');
        config(['media-processing.storage.service_artifact_disk' => 'artifacts']);
        $this->answersFile = tempnam(sys_get_temp_dir(), 'answers');
    }

    protected function tearDown(): void
    {
        @unlink($this->answersFile);
        parent::tearDown();
    }

    #[Test]
    public function preview_reports_a_reusable_answer_and_writes_nothing(): void
    {
        $section = $this->section();
        $this->writeAnswers([$section->id => $this->answer($section)]);
        $before = $section->fresh()->getRawOriginal();

        $this->artisan('talk-types:reuse-earlier-answers', ['files' => [$this->answersFile]])
            ->expectsOutputToContain('reusable 1')
            ->assertSuccessful();

        $this->assertSame($before, $section->fresh()->getRawOriginal());
    }

    #[Test]
    public function apply_confirms_the_type_with_provenance_and_a_repeat_changes_nothing(): void
    {
        $section = $this->section();
        $user = User::factory()->create();
        $this->writeAnswers([$section->id => $this->answer($section)]);
        $this->mock(AnsweredTalkPublication::class)->shouldReceive('afterAnswer')->once()->andReturnFalse();

        $this->artisan('talk-types:reuse-earlier-answers', ['files' => [$this->answersFile], '--apply' => true, '--user' => $user->id])
            ->expectsOutputToContain('applied 1')
            ->assertSuccessful();

        $section->refresh();
        $reviewed = $section->metadata->talkType->reviewed;
        $this->assertSame('childrens_talk', $reviewed['value']);
        $this->assertSame('earlier_answer', $reviewed['source']);
        $this->assertSame($user->id, $reviewed['user_id']);
        $this->assertSame('2026-11-12T10:00:00.000Z', $reviewed['answered_at']);
        $this->assertSame(basename($this->answersFile), $reviewed['answer_file']);
        $this->assertSame(hash('sha256', self::TRANSCRIPT), $reviewed['transcript_sha256']);
        $this->assertSame('Jane', $section->metadata->toArray()['talk_speaker']['reviewed']['speaker_name'], 'the speaker answer is untouched');
        $this->assertTrue($section->needs_manual_review, 'a type answer confirms nothing else');

        $before = $section->fresh()->getRawOriginal();
        $this->artisan('talk-types:reuse-earlier-answers', ['files' => [$this->answersFile], '--apply' => true, '--user' => $user->id])
            ->expectsOutputToContain('unchanged 1')
            ->assertSuccessful();
        $this->assertSame($before, $section->fresh()->getRawOriginal());
    }

    #[Test]
    public function changed_evidence_or_a_later_ruling_prevents_reuse(): void
    {
        $user = User::factory()->create();
        $moved = $this->section();
        $moved->forceFill(['end_time' => 158.5, 'duration' => 58.5])->save();
        $retranscribed = $this->section();
        $answeredLater = $this->section(['talk_type' => ['proposed' => null, 'reviewed' => ['value' => 'church_update', 'user_id' => $user->id]]]);
        $automatic = $this->section(['talk_type' => ['proposed' => 'childrens_talk', 'reviewed' => ['value' => 'childrens_talk', 'source' => 'automatic', 'rule' => 'T12']]]);
        $noneOfFour = $this->section();
        $retyped = $this->section();
        $retyped->forceFill(['section_type' => ServiceSectionType::Prayer])->save();
        $otherRun = $this->section();

        $answers = [
            $moved->id => $this->answer($moved, ['end_seconds' => 160]),
            $retranscribed->id => $this->answer($retranscribed, ['transcript_sha256' => hash('sha256', 'older transcript')]),
            $answeredLater->id => $this->answer($answeredLater),
            $automatic->id => $this->answer($automatic),
            $noneOfFour->id => $this->answer($noneOfFour, ['choice' => 'none_of_four']),
            $retyped->id => $this->answer($retyped),
            999999 => ['run_id' => 1, 'choice' => 'childrens_talk', 'start_seconds' => 1, 'end_seconds' => 2, 'transcript_sha256' => 'x'],
            $otherRun->id => $this->answer($otherRun, ['run_id' => 0]),
        ];
        $this->writeAnswers($answers);
        $before = ServiceSection::query()->orderBy('id')->get()->map->getRawOriginal()->all();
        $this->mock(AnsweredTalkPublication::class)->shouldNotReceive('afterAnswer');

        $this->artisan('talk-types:reuse-earlier-answers', ['files' => [$this->answersFile], '--apply' => true, '--user' => $user->id])
            ->expectsOutputToContain('span_changed')
            ->expectsOutputToContain('transcript_changed')
            ->expectsOutputToContain('already_answered')
            ->expectsOutputToContain('choice_meaning_changed')
            ->expectsOutputToContain('no_longer_a_short_talk')
            ->expectsOutputToContain('section_missing')
            ->expectsOutputToContain('run_changed')
            ->expectsOutputToContain('refused 8')
            ->assertSuccessful();

        $this->assertSame($before, ServiceSection::query()->orderBy('id')->get()->map->getRawOriginal()->all());
    }

    #[Test]
    public function apply_requires_an_existing_user(): void
    {
        $this->writeAnswers([]);

        $this->artisan('talk-types:reuse-earlier-answers', ['files' => [$this->answersFile], '--apply' => true])
            ->assertFailed();
        $this->artisan('talk-types:reuse-earlier-answers', ['files' => [$this->answersFile], '--apply' => true, '--user' => 424242])
            ->assertFailed();
    }

    #[Test]
    public function an_unreadable_file_fails(): void
    {
        file_put_contents($this->answersFile, 'not json');

        $this->artisan('talk-types:reuse-earlier-answers', ['files' => [$this->answersFile]])->assertFailed();
    }

    /** @param  array<string, mixed>  $metadata */
    private function section(array $metadata = []): ServiceSection
    {
        $run = MediaProcessingLog::factory()->livestream()->completed()->create(['extracted_service' => 'morning', 'current_step' => 'cleanup']);
        Storage::disk('artifacts')->put('service-transcripts/run-'.$run->id.'.json', self::TRANSCRIPT);
        $run->putServiceTranscriptPath('service-transcripts/run-'.$run->id.'.json');

        return ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id, 'church_service_item_id' => null, 'section_order' => 1,
            'section_type' => ServiceSectionType::ShortTalk, 'title' => 'Talk', 'start_time' => 100, 'end_time' => 160,
            'needs_manual_review' => true,
            'metadata' => array_replace(['talk_speaker' => ['reviewed' => ['speaker_name' => 'Jane']]], $metadata),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function answer(ServiceSection $section, array $overrides = []): array
    {
        return array_replace([
            'choice' => 'childrens_talk', 'question' => 'What type of talk is this?', 'run_id' => $section->media_processing_log_id,
            'section_id' => $section->id, 'start_seconds' => 100, 'end_seconds' => 160,
            'saved_at' => '2026-11-12T10:00:00.000Z', 'transcript_sha256' => hash('sha256', self::TRANSCRIPT),
        ], $overrides);
    }

    /** @param  array<int|string, array<string, mixed>>  $answers */
    private function writeAnswers(array $answers): void
    {
        file_put_contents($this->answersFile, json_encode((object) $answers, JSON_THROW_ON_ERROR));
    }
}
