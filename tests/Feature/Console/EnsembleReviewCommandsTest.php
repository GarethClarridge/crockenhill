<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Actions\ServiceReview\AnswerServiceStructureEnsembleQuestion;
use App\Contracts\ServiceStructureInterface;
use App\Data\ChurchServiceTranscript;
use App\Data\ServiceStructure;
use App\Data\ServiceStructureSection;
use App\Enums\ProcessingStatus;
use App\Enums\ServiceSectionType;
use App\Jobs\DetectServiceStructure;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\LivestreamSegment;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\User;
use App\Services\ChurchService\ServiceSectionSyncService;
use App\Services\ChurchService\Structure\EnsembleQuestionFocus;
use App\Services\ChurchService\Structure\EnsembleReviewExport;
use App\Services\ChurchService\Structure\EnsembleReviewGate;
use App\Services\ChurchService\Structure\MockServiceStructureService;
use App\Services\ChurchService\Structure\ServiceStructureEnsembleReplay;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\ChurchService\Structure\SilenceSnapService;
use App\Services\ChurchService\Structure\SplitSermonParts;
use App\Services\HistoricMedia\HistoricRoundDispatch;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Services\Sermon\SermonCandidateConfidenceService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\Support\AudioTimelineFixture;
use Tests\Support\BanksNoWordOutputEdges;
use Tests\TestCase;

class EnsembleReviewCommandsTest extends TestCase
{
    use BanksNoWordOutputEdges;
    use CreatesHistoricImportOperations;
    use DatabaseTransactions;

    private string $out;

    private int $operatorId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(HistoricRoundDispatch::class)
            ->shouldReceive('attempt')
            ->andReturnUsing(static fn ($directory, $snapshot, $stage, $runId, $canary, $dispatch): array => $dispatch());

        Storage::fake('local');
        Process::fake();
        Config::set('media-processing.storage.temp_disk', 'local');
        Config::set('media-processing.service_structure.detector', 'mock');
        $this->out = storage_path('framework/testing/ensemble-review-'.getmypid());
        File::deleteDirectory($this->out);
    }

    protected function tearDown(): void
    {
        MockServiceStructureService::useStructure(null);
        File::deleteDirectory($this->out);

        parent::tearDown();
    }

    #[Test]
    public function an_answer_banked_after_media_exists_requires_recomposition_before_tier_c(): void
    {
        $log = $this->disputedRun();
        $projection = $log->processing_metadata?->raw['service_structure_projection'] ?? null;
        $this->assertIsArray($projection);
        $log->update(['historic_import_operation_id' => $this->createHistoricImportOperation()->id, 'sermon_id' => Sermon::factory()->create()->id, 'status' => ProcessingStatus::Completed]);
        $snapshot = 'ensemble-review-test-'.getmypid().'/before.json';
        File::ensureDirectoryExists(storage_path('app/private/'.dirname($snapshot)));
        $this->artisan('historic-import:rerun-snapshot', ['runs' => [$log->id], '--output' => $snapshot])->assertSuccessful();
        $commit = json_decode((string) file_get_contents(storage_path('app/private/'.$snapshot)), true)['git_commit'];
        $log->putCorpusRerunStamp(['git_commit' => $commit, 'media' => 'deferred', 'media_recorded_at' => now()->toIso8601String(), 'worker_commit' => $commit]);
        $this->artisan('structure:ensemble-export-questions', ['runs' => [$log->id], '--out' => $this->out])->assertSuccessful();
        $answers = "{$this->out}/answers.json";
        file_put_contents($answers, json_encode([['question_id' => "{$log->id}-q0", 'choice' => 'alt1']]));
        $this->artisan('structure:ensemble-apply-answers', ['export' => $this->out, 'answers' => $answers, '--operator' => (string) $this->operatorId, '--execute' => true])->assertSuccessful();
        Bus::fake();

        $this->artisan('historic-import:rerun-extract', ['snapshot' => $snapshot, '--all' => true, '--execute' => true])
            ->expectsOutputToContain('historic-import:rerun-recompose')
            ->assertSuccessful();

        $result = app(ProcessingRunOrchestrator::class)->reExtract($log->fresh());
        $this->assertFalse($result->success);
        $this->assertStringContainsString('historic-import:rerun-recompose', $result->message);
        Bus::assertNothingDispatched();
        $this->assertSame($projection, $log->fresh()->processing_metadata?->raw['service_structure_projection']);

        $log->writeProcessingMetadata(static function (array $metadata): array {
            $bank = $metadata['service_structure_ensemble'];
            $metadata[DetectServiceStructure::RECOMPOSE_KEY] = ['attempt_id' => end($bank)['attempt_id']];

            return $metadata;
        });
        $this->handleJob(
            new DetectServiceStructure($log->fresh()),
            app(ServiceStructureInterface::class),
            app(SilenceSnapService::class),
            app(ServiceStructureValidator::class),
            app(ServiceSectionSyncService::class),
            app(SermonCandidateConfidenceService::class),
        );
        $this->assertNull(app(EnsembleReviewGate::class)->projectionRefusal($log->fresh()));
        $this->assertNotSame($projection, $log->fresh()->processing_metadata?->raw['service_structure_projection']);
        File::deleteDirectory(storage_path('app/private/'.dirname($snapshot)));
    }

    #[Test]
    public function the_export_lists_open_questions_and_majority_decisions_with_a_whole_passage_clip_each(): void
    {
        $log = $this->disputedRun();

        $this->artisan('structure:ensemble-export-questions', ['runs' => [$log->id], '--out' => $this->out])
            ->assertSuccessful();

        $map = json_decode((string) file_get_contents("{$this->out}/answers-map.json"), true)['items'];
        $question = $map["{$log->id}-q0"];
        $decision = $map["{$log->id}-m0"];

        $this->assertSame(['bible_reading', false], [$question['type'], $question['decided']]);
        $this->assertSame(['short_talk', true], [$decision['type'], $decision['decided']]);
        $this->assertSame(['kind' => 'choose', 'slot' => 2], $question['answers']['alt1']);
        $this->assertSame('accept', $question['answers']['either']['kind']);
        $this->assertSame('correct', $question['answers']['neither']['kind']);

        $page = (string) file_get_contents("{$this->out}/index.html");
        $this->assertStringContainsString('const QUESTIONS = [', $page);
        $this->assertStringContainsString("\"id\":\"{$log->id}-m0\"", $page);
        $this->assertStringContainsString('db.doc("rulings/" + q.id).set(body)', $page);
        $this->assertStringContainsString('Settled by majority vote', $page);
        $this->assertStringContainsString('Reload audio', $page);

        Process::assertRan(fn ($process): bool => in_array("{$this->out}/clips/{$log->id}-q0-0.mp3", $process->command, true)
            && in_array('405', $process->command, true)
            && in_array('605', $process->command, true));
    }

    #[Test]
    public function applying_saved_answers_records_them_and_reports_what_needs_a_correction(): void
    {
        $log = $this->disputedRun();
        $this->artisan('structure:ensemble-export-questions', ['runs' => [$log->id], '--out' => $this->out])->assertSuccessful();
        $answers = "{$this->out}/answers.json";
        file_put_contents($answers, json_encode([
            ['id' => "{$log->id}-q0", 'data' => ['choice' => 'alt1', 'choice_label' => 'Version B', 'note' => '']],
            ['question_id' => "{$log->id}-m0", 'choice' => 'neither', 'note' => 'The talk ends at 6:10'],
        ]));

        $this->artisan('structure:ensemble-apply-answers', ['export' => $this->out, 'answers' => $answers, '--operator' => (string) $this->operatorId])
            ->assertSuccessful();
        $this->assertSame([], $log->fresh()->processing_metadata?->raw['service_structure_ensemble_rulings'] ?? []);

        $this->artisan('structure:ensemble-apply-answers', ['export' => $this->out, 'answers' => $answers, '--operator' => (string) $this->operatorId, '--execute' => true])
            ->expectsOutputToContain("{$log->id}-q0: applied (choose)")
            ->expectsOutputToContain('1 applied, 0 failed, 1 need attention.')
            ->assertFailed();

        $this->assertIsArray($log->fresh()->processing_metadata?->raw['service_structure_projection'] ?? null);
        $this->assertNull(app(EnsembleReviewGate::class)->projectionRefusal($log->fresh()));
        $rulings = $log->fresh()->processing_metadata?->raw['service_structure_ensemble_rulings'];
        $this->assertCount(1, $rulings);
        $this->assertSame('Luke 15:1-10', $rulings[0]['resolution']['sections'][0]['reading_reference']);
    }

    /**
     * Canary 12, 949 (operator, 2026-10-06): "It's really one question: is the intro and reading
     * part of the sermon or not?" The sermon's start and the reading's presence were asked apart
     * over one stretch; answered "either" and "Version A" they overlapped, and neither applied
     * (F06). They are asked once, with whole-stretch versions, and one answer settles both.
     */
    #[Test]
    public function a_reading_and_the_sermon_start_it_decides_are_asked_as_one_question(): void
    {
        $log = $this->interruptedSermonRun();

        $this->artisan('structure:ensemble-export-questions', ['runs' => [$log->id], '--out' => $this->out])->assertSuccessful();

        $map = json_decode((string) file_get_contents("{$this->out}/answers-map.json"), true)['items'];
        $this->assertSame(["{$log->id}-q0"], array_keys($map));
        $question = $map["{$log->id}-q0"];
        $this->assertSame('sermon', $question['type']);
        $this->assertCount(2, $question['answers']['alt0']['parts']);
        $parts = static fn (string $choice): array => array_map(static fn (array $part): array => [$part['kind'], $part['slot']], $question['answers'][$choice]['parts']);
        $this->assertSame([['choose', 0], ['accept', null]], $parts('alt0'), 'one sermon from the introduction, with the reading inside it');
        $this->assertSame([['choose', 2], ['choose', 2]], $parts('alt1'), 'the reading on its own, the sermon after it');
        $this->assertSame($parts('alt0'), $parts('either'), 'either keeps the composed version whole');
        $this->assertSame([['correct', null], ['defer', null]], $parts('neither'));
        $this->assertSame([['defer', null], ['defer', null]], $parts('defer'));
        $page = (string) file_get_contents("{$this->out}/index.html");
        $this->assertStringContainsString('part of the sermon', $page);
    }

    #[Test]
    public function one_answer_to_the_grouped_question_settles_the_stretch_coherently(): void
    {
        $log = $this->interruptedSermonRun();
        $this->artisan('structure:ensemble-export-questions', ['runs' => [$log->id], '--out' => $this->out])->assertSuccessful();
        $answers = "{$this->out}/answers.json";
        file_put_contents($answers, json_encode([
            ['question_id' => "{$log->id}-q0", 'choice' => 'alt0', 'choice_label' => 'Yes', 'note' => 'The reading is part of the sermon.'],
        ]));

        $this->artisan('structure:ensemble-apply-answers', ['export' => $this->out, 'answers' => $answers, '--operator' => (string) $this->operatorId, '--execute' => true])
            ->expectsOutputToContain('2 applied, 0 failed, 0 need attention.')
            ->assertSuccessful();

        $sections = $log->fresh()->serviceSections()->orderBy('start_time')->get();
        $this->assertSame([], $sections->where('section_type', ServiceSectionType::BibleReading)->values()->all());
        $sermon = $sections->firstWhere('section_type', ServiceSectionType::Sermon);
        $this->assertEqualsWithDelta(420.0, (float) $sermon->start_time, 1.0);
        $replayed = app(EnsembleReviewExport::class)->items($log->fresh());
        $this->assertSame([], array_values(array_filter($replayed, static fn (array $item): bool => ! $item['decided'])), 'nothing reopened');
    }

    /**
     * 1148 (2026-10-16): two drafts preach one sermon either side of a hymn, two call its first
     * part a talk. The operator answered "one sermon in parts", which keeps a sermon on both sides;
     * the answered whole must be joined as each draft is (D21), or it fails as two sermons and the
     * second half is lost.
     */
    #[Test]
    public function answering_both_parts_a_sermon_joins_them_into_one(): void
    {
        $log = $this->sermonInPartsRun();
        $this->artisan('structure:ensemble-export-questions', ['runs' => [$log->id], '--out' => $this->out])->assertSuccessful();
        $map = json_decode((string) file_get_contents("{$this->out}/answers-map.json"), true)['items'];
        $answers = [];
        foreach ($map as $id => $item) {
            $answers[] = ['question_id' => $id, 'choice' => $item['type'] === 'sermon' ? 'alt0' : 'none', 'choice_label' => '', 'note' => 'One sermon in parts.'];
        }
        file_put_contents("{$this->out}/answers.json", json_encode($answers));

        $this->artisan('structure:ensemble-apply-answers', ['export' => $this->out, 'answers' => "{$this->out}/answers.json", '--operator' => (string) $this->operatorId, '--execute' => true])
            ->expectsOutputToContain('0 failed')
            ->assertSuccessful();

        $sections = $log->fresh()->serviceSections()->orderBy('start_time')->get();
        $this->assertCount(1, $sections->where('section_type', ServiceSectionType::Sermon));
        $this->assertSame([], $sections->where('section_type', ServiceSectionType::ShortTalk)->values()->all());
        $part = $sections->first(static fn ($section): bool => $section->section_type === ServiceSectionType::Other && (float) $section->start_time >= 1499.0);
        $this->assertNotNull($part, 'the second part is kept');
        $this->assertContains(SplitSermonParts::NOTE, $part->metadata->raw['ai_notes'] ?? []);
    }

    /**
     * Canary 13, 964: half the drafts end a children's talk and read Deuteronomy 6 after it; the
     * other half run the talk through the reading. Asked as "where does the talk end?" and "is
     * there a reading?", the two could be answered inconsistently. It is one question, as for a
     * sermon.
     */
    #[Test]
    public function a_reading_and_the_talk_end_it_decides_are_asked_as_one_question(): void
    {
        $log = $this->talkThroughReadingRun();

        $this->artisan('structure:ensemble-export-questions', ['runs' => [$log->id], '--out' => $this->out])->assertSuccessful();

        $map = json_decode((string) file_get_contents("{$this->out}/answers-map.json"), true)['items'];
        $this->assertSame(["{$log->id}-q0"], array_keys($map));
        $question = $map["{$log->id}-q0"];
        $this->assertSame('short_talk', $question['type']);
        $parts = static fn (string $choice): array => array_map(static fn (array $part): array => [$part['kind'], $part['slot']], $question['answers'][$choice]['parts']);
        $this->assertSame([['choose', 0], ['accept', null]], $parts('alt0'), 'one talk, with the reading inside it');
        $this->assertSame([['choose', 2], ['choose', 2]], $parts('alt1'), 'the talk, then the reading on its own');
        $page = (string) file_get_contents("{$this->out}/index.html");
        $this->assertStringContainsString('part of the short talk', $page);
        $this->assertStringNotContainsString('part of the sermon', $page);
    }

    #[Test]
    public function one_answer_to_the_grouped_talk_question_settles_the_stretch_coherently(): void
    {
        $log = $this->talkThroughReadingRun();
        $this->artisan('structure:ensemble-export-questions', ['runs' => [$log->id], '--out' => $this->out])->assertSuccessful();
        $answers = "{$this->out}/answers.json";
        file_put_contents($answers, json_encode([
            ['question_id' => "{$log->id}-q0", 'choice' => 'alt1', 'choice_label' => 'No', 'note' => ''],
        ]));

        $this->artisan('structure:ensemble-apply-answers', ['export' => $this->out, 'answers' => $answers, '--operator' => (string) $this->operatorId, '--execute' => true])
            ->expectsOutputToContain('2 applied, 0 failed, 0 need attention.')
            ->assertSuccessful();

        $sections = $log->fresh()->serviceSections()->orderBy('start_time')->get();
        $this->assertEqualsWithDelta(400.0, (float) $sections->firstWhere('section_type', ServiceSectionType::ShortTalk)->end_time, 1.0);
        $this->assertCount(1, $sections->where('section_type', ServiceSectionType::BibleReading));
        $replayed = app(EnsembleReviewExport::class)->items($log->fresh());
        $this->assertSame([], array_values(array_filter($replayed, static fn (array $item): bool => ! $item['decided'])), 'nothing reopened');
    }

    /**
     * Repair pass, 1005 (2026-10-10): the drafts cut the sermon four ways, so none was written and
     * no answer could pass validation on its own, the reading's included, until the sermon's
     * was in. The answers saved for a run are recorded together and validated once.
     */
    #[Test]
    public function a_run_s_answers_are_applied_together_so_one_can_depend_on_another(): void
    {
        $log = $this->sermonCutFourWaysRun();
        $this->artisan('structure:ensemble-export-questions', ['runs' => [$log->id], '--out' => $this->out])->assertSuccessful();
        $map = json_decode((string) file_get_contents("{$this->out}/answers-map.json"), true)['items'];
        $types = array_map(static fn (array $item): string => $item['type'], $map);
        $this->assertSame(['bible_reading', 'sermon', 'bible_reading'], array_values($types));
        // The operator's 1005 ruling: one sermon from the early start to the late end, both readings inside it.
        $answers = "{$this->out}/answers.json";
        file_put_contents($answers, json_encode(array_map(
            static fn (string $id, string $type): array => ['question_id' => $id, 'choice' => $type === 'sermon' ? 'alt0' : 'none', 'choice_label' => '', 'note' => ''],
            array_keys($types),
            $types,
        )));

        $this->artisan('structure:ensemble-apply-answers', ['export' => $this->out, 'answers' => $answers, '--operator' => (string) $this->operatorId, '--execute' => true])
            ->expectsOutputToContain('3 applied, 0 failed, 0 need attention.')
            ->assertSuccessful();

        $this->assertCount(3, $log->fresh()->processing_metadata?->raw['service_structure_ensemble_rulings'] ?? []);
        $sermons = $log->fresh()->serviceSections()->where('section_type', ServiceSectionType::Sermon)->get();
        $this->assertCount(1, $sermons);
        $this->assertEqualsWithDelta(600.0, (float) $sermons[0]->start_time, 1.0);
        $this->assertEqualsWithDelta(2200.0, (float) $sermons[0]->end_time, 1.0);
        $this->assertCount(0, $log->fresh()->serviceSections()->where('section_type', ServiceSectionType::BibleReading)->get());
    }

    /**
     * A run's answers stand or fall together: one that cannot apply records none of them, so the
     * run is never left half answered.
     */
    #[Test]
    public function a_run_s_answers_are_refused_together_when_they_do_not_validate_together(): void
    {
        $log = $this->sermonCutFourWaysRun();
        $this->artisan('structure:ensemble-export-questions', ['runs' => [$log->id], '--out' => $this->out])->assertSuccessful();
        $map = json_decode((string) file_get_contents("{$this->out}/answers-map.json"), true)['items'];
        $readings = array_keys(array_filter($map, static fn (array $item): bool => $item['type'] === 'bible_reading'));
        $answers = "{$this->out}/answers.json";
        file_put_contents($answers, json_encode(array_map(
            static fn (string $id): array => ['question_id' => $id, 'choice' => 'none', 'choice_label' => '', 'note' => ''],
            $readings,
        )));

        $this->artisan('structure:ensemble-apply-answers', ['export' => $this->out, 'answers' => $answers, '--operator' => (string) $this->operatorId, '--execute' => true])
            ->expectsOutputToContain('0 applied, 2 failed, 0 need attention.')
            ->assertFailed();

        $this->assertSame([], $log->fresh()->processing_metadata?->raw['service_structure_ensemble_rulings'] ?? []);
    }

    /**
     * A page is saved as it is answered, so its answers can be applied, then applied again with
     * more of them: an answer already recorded unchanged is skipped, and the rest still go in.
     */
    #[Test]
    public function answers_applied_from_a_page_already_do_not_block_the_page_s_later_answers(): void
    {
        $log = $this->disputedRun();
        $this->artisan('structure:ensemble-export-questions', ['runs' => [$log->id], '--out' => $this->out])->assertSuccessful();
        $answers = "{$this->out}/answers.json";
        $first = ['question_id' => "{$log->id}-q0", 'choice' => 'alt1', 'choice_label' => 'Version B', 'note' => ''];
        file_put_contents($answers, json_encode([$first]));
        $this->artisan('structure:ensemble-apply-answers', ['export' => $this->out, 'answers' => $answers, '--operator' => (string) $this->operatorId, '--execute' => true])
            ->assertSuccessful();

        file_put_contents($answers, json_encode([
            $first,
            ['question_id' => "{$log->id}-m0", 'choice' => 'alt0', 'choice_label' => 'Version A', 'note' => ''],
        ]));

        $this->artisan('structure:ensemble-apply-answers', ['export' => $this->out, 'answers' => $answers, '--operator' => (string) $this->operatorId, '--execute' => true])
            ->expectsOutputToContain("{$log->id}-q0: already applied (choose)")
            ->expectsOutputToContain("{$log->id}-m0: applied (choose)")
            ->expectsOutputToContain('2 applied, 0 failed, 0 need attention.')
            ->assertSuccessful();

        $rulings = $log->fresh()->processing_metadata?->raw['service_structure_ensemble_rulings'];
        $this->assertSame(['choose', 'choose'], array_column($rulings, 'kind'));
        $this->assertSame([1, 1], array_column($rulings, 'revision'), 'the repeat is not recorded again');
    }

    /**
     * An answer that differs from the one recorded is a change of mind, not a repeat: it is
     * refused by name and nothing from that run's batch is recorded.
     */
    #[Test]
    public function a_changed_answer_to_an_answered_question_is_refused_by_name(): void
    {
        $log = $this->disputedRun();
        $this->artisan('structure:ensemble-export-questions', ['runs' => [$log->id], '--out' => $this->out])->assertSuccessful();
        $answers = "{$this->out}/answers.json";
        file_put_contents($answers, json_encode([['question_id' => "{$log->id}-q0", 'choice' => 'alt1', 'choice_label' => 'Version B', 'note' => '']]));
        $this->artisan('structure:ensemble-apply-answers', ['export' => $this->out, 'answers' => $answers, '--operator' => (string) $this->operatorId, '--execute' => true])
            ->assertSuccessful();

        file_put_contents($answers, json_encode([
            ['question_id' => "{$log->id}-q0", 'choice' => 'alt0', 'choice_label' => 'Version A', 'note' => ''],
            ['question_id' => "{$log->id}-m0", 'choice' => 'alt0', 'choice_label' => 'Version A', 'note' => ''],
        ]));

        $this->artisan('structure:ensemble-apply-answers', ['export' => $this->out, 'answers' => $answers, '--operator' => (string) $this->operatorId, '--execute' => true])
            ->expectsOutputToContain('already answered differently')
            ->expectsOutputToContain('0 applied, 2 failed, 0 need attention.')
            ->assertFailed();

        $this->assertCount(1, $log->fresh()->processing_metadata?->raw['service_structure_ensemble_rulings']);
    }

    /** Operator ruling 2026-10-10: a talk edge every draft agrees on is no longer asked. */
    /**
     * 1342 (operator, 2026-10-14): the pre-recorded reading looped, replaying its opening before
     * the next item cut it off. It is asked, never trimmed unasked: "looped" ends the reading
     * before the replay, and "it belongs here" keeps it, as a psalm repeating its opening would.
     */
    #[Test]
    public function a_reading_whose_opening_replays_at_its_end_is_asked_and_either_answer_applies(): void
    {
        foreach (['alt0' => 588.0, 'keep' => 600.0] as $choice => $readingEnd) {
            $log = $this->loopedReadingRun();
            File::deleteDirectory($this->out);

            $this->artisan('structure:ensemble-export-questions', ['runs' => [$log->id], '--out' => $this->out])->assertSuccessful();

            $items = json_decode((string) file_get_contents("{$this->out}/answers-map.json"), true)['items'];
            $open = array_values(array_filter($items, static fn (array $item): bool => ! $item['decided']));
            $this->assertCount(1, $open);
            $this->assertSame(['alt0', 'keep', 'neither', 'defer'], array_keys($open[0]['answers']));
            $this->assertSame('accept', $open[0]['answers']['keep']['kind']);
            $this->assertStringContainsString('What is the repeat?', (string) file_get_contents("{$this->out}/index.html"));

            $answers = "{$this->out}/answers.json";
            file_put_contents($answers, json_encode([['question_id' => "{$log->id}-q0", 'choice' => $choice, 'note' => '']]));
            $this->artisan('structure:ensemble-apply-answers', ['export' => $this->out, 'answers' => $answers, '--operator' => (string) $this->operatorId, '--execute' => true])
                ->expectsOutputToContain('1 applied, 0 failed')
                ->assertSuccessful();

            $raw = $log->fresh()->processing_metadata?->raw ?? [];
            $replayed = app(ServiceStructureEnsembleReplay::class)->replay(end($raw['service_structure_ensemble']), $raw['service_structure_ensemble_rulings'], $log->fresh());
            $reading = array_values(array_filter($replayed['structure']['sections'], static fn (array $section): bool => $section['type'] === 'bible_reading'));

            $this->assertSame([], $replayed['disputes'], "answered {$choice}");
            $this->assertEqualsWithDelta($readingEnd, $reading[0]['end_time'], 1.0, "answered {$choice}");
        }
    }

    #[Test]
    public function a_talk_edge_every_draft_agrees_on_is_not_asked(): void
    {
        $log = $this->agreedRun(talkEnd: 400.0, prayer: true, neighbourType: 'notices');

        $this->artisan('structure:ensemble-export-questions', ['runs' => [$log->id], '--out' => $this->out])
            ->assertSuccessful();

        $items = json_decode((string) file_get_contents("{$this->out}/answers-map.json"), true)['items'];
        $this->assertSame([], array_values(array_filter($items, static fn (array $item): bool => ! $item['decided'])));
    }

    /**
     * The samples measure what the queue cannot: how often a three-to-one vote is wrong, and how
     * often a cut nobody was asked about is wrong. A cut answer is recorded, never applied.
     */
    #[Test]
    public function sampled_decisions_are_asked_and_sampled_cuts_are_recorded_not_applied(): void
    {
        $disputed = $this->disputedRun();
        $quiet = $this->agreedRun(talkEnd: 400.0, prayer: false);

        $this->artisan('structure:ensemble-export-questions', [
            'runs' => [$disputed->id, $quiet->id],
            '--out' => $this->out,
            '--sample-decided' => 1,
            '--sample-cuts' => 1,
            '--seed' => 7,
        ])->assertSuccessful();

        $export = json_decode((string) file_get_contents("{$this->out}/answers-map.json"), true);
        $this->assertSame(['seed' => 7, 'decided' => 1, 'cuts' => 1], $export['samples']);
        $this->assertTrue($export['items']["{$disputed->id}-m0"]['sampled']);
        $this->assertSame('sample_cut', $export['items']["{$quiet->id}-c0"]['type']);
        $this->assertStringContainsString('Sampled majority decision', (string) file_get_contents("{$this->out}/index.html"));

        $answers = "{$this->out}/answers.json";
        file_put_contents($answers, json_encode([
            ['question_id' => "{$quiet->id}-c0", 'choice' => 'wrong', 'note' => 'The cut starts in the prayer'],
        ]));

        $this->artisan('structure:ensemble-apply-answers', ['export' => $this->out, 'answers' => $answers, '--operator' => (string) $this->operatorId, '--execute' => true])
            ->expectsOutputToContain('Sampled cuts: 1 heard, 0 right, 1 wrong')
            ->expectsOutputToContain("Run {$quiet->id}: sampled cut judged wrong")
            ->assertSuccessful();

        $recorded = json_decode((string) file_get_contents("{$this->out}/sample-results.json"), true)['samples'];
        $this->assertSame([['id' => "{$quiet->id}-c0", 'run' => $quiet->id, 'answer' => 'sample_wrong', 'note' => 'The cut starts in the prayer']], $recorded);
        $this->assertSame([], $quiet->fresh()->processing_metadata?->raw['service_structure_ensemble_rulings'] ?? []);
    }

    #[Test]
    public function the_batch_report_counts_questions_answers_and_review_cost(): void
    {
        $log = $this->disputedRun();
        $this->artisan('structure:ensemble-export-questions', ['runs' => [$log->id], '--out' => $this->out])->assertSuccessful();
        $answers = "{$this->out}/answers.json";
        file_put_contents($answers, json_encode([['question_id' => "{$log->id}-q0", 'choice' => 'alt1', 'note' => '']]));
        $this->artisan('structure:ensemble-apply-answers', ['export' => $this->out, 'answers' => $answers, '--operator' => (string) $this->operatorId, '--execute' => true])->assertSuccessful();
        $reportPath = "{$this->out}/batch-report.json";

        $this->artisan('structure:ensemble-batch-report', ['runs' => [$log->id], '--export' => [$this->out], '--report' => $reportPath])
            ->expectsOutputToContain('Open questions (per run)')
            ->assertSuccessful();

        $report = json_decode((string) file_get_contents($reportPath), true);
        $this->assertSame(1, $report['runs']);
        $this->assertSame(0, $report['open_questions']);
        $this->assertSame(1, $report['majority_decisions']);
        $this->assertSame(['choose' => 1], $report['answers_by_kind']);
        $this->assertSame([1, 0], [$report['corrections'], $report['confirmations']]);
        $this->assertSame(1, $report['applied']);
        $this->assertSame(1, $report['review_minutes_estimate']);
    }

    /** Register Q17: a judgement call is neither a confirmation nor a correction; it lists its class. */
    #[Test]
    public function the_batch_report_lists_judgement_calls_by_class_apart_from_confirmations(): void
    {
        $log = $this->disputedRun();
        $bank = $log->processing_metadata?->raw['service_structure_ensemble'] ?? [];
        $dispute = app(ServiceStructureEnsembleReplay::class)->replay(end($bank), [], $log)['disputes'][0];
        File::ensureDirectoryExists($this->out);
        app(AnswerServiceStructureEnsembleQuestion::class)->executeAll($log->id, [[
            'question_id' => (string) $dispute['question_id'],
            'kind' => 'accept',
            'judgement_class' => EnsembleQuestionFocus::judgementClass($dispute),
        ]], User::query()->findOrFail($this->operatorId));
        $reportPath = "{$this->out}/judgement-report.json";

        $this->artisan('structure:ensemble-batch-report', ['runs' => [$log->id], '--report' => $reportPath])
            ->expectsOutputToContain('Judgement calls (classes needing a default)')
            ->assertSuccessful();

        $report = json_decode((string) file_get_contents($reportPath), true);
        $this->assertSame(1, $report['judgement_calls']);
        $this->assertSame([EnsembleQuestionFocus::judgementClass($dispute) => 1], $report['judgement_classes']);
        $this->assertSame([0, 0], [$report['corrections'], $report['confirmations']]);
    }

    #[Test]
    public function the_batch_report_has_no_redraw_comparison_for_a_run_with_one_attempt(): void
    {
        $log = $this->redrawRun([[['type' => 'welcome', 'start_time' => 0.0, 'end_time' => 120.0]]]);
        $reportPath = "{$this->out}/redraw-none.json";
        File::ensureDirectoryExists($this->out);

        $this->artisan('structure:ensemble-batch-report', ['runs' => [$log->id], '--report' => $reportPath])->assertSuccessful();

        $redraw = json_decode((string) file_get_contents($reportPath), true)['redraw'];
        $this->assertSame(0, $redraw['runs_compared']);
        $this->assertSame(0, $redraw['runs_changed']);
        $this->assertSame([], $redraw['changes']);
        $this->assertSame([], $redraw['k16_flips']);
    }

    #[Test]
    public function an_unchanged_redraw_is_compared_and_reports_no_change(): void
    {
        $sections = [
            ['type' => 'welcome', 'title' => 'Welcome', 'start_time' => 0.0, 'end_time' => 120.0],
            ['type' => 'sermon', 'title' => 'Luke 15', 'start_time' => 600.0, 'end_time' => 2200.0],
        ];
        $moved = $sections;
        $moved[1]['end_time'] = 2200.3;
        $log = $this->redrawRun([$sections, $moved]);
        $reportPath = "{$this->out}/redraw-same.json";
        File::ensureDirectoryExists($this->out);

        $this->artisan('structure:ensemble-batch-report', ['runs' => [$log->id], '--report' => $reportPath])->assertSuccessful();

        $redraw = json_decode((string) file_get_contents($reportPath), true)['redraw'];
        $this->assertSame([1, 0], [$redraw['runs_compared'], $redraw['runs_changed']]);
        $this->assertSame([], $redraw['changes']);
    }

    #[Test]
    public function a_moved_retyped_retitled_added_and_removed_section_is_listed_with_before_and_after(): void
    {
        $before = [
            ['type' => 'welcome', 'title' => 'Welcome', 'start_time' => 0.0, 'end_time' => 120.0],
            ['type' => 'short_talk', 'title' => 'Children', 'start_time' => 130.0, 'end_time' => 400.0],
            ['type' => 'prayer', 'title' => 'Prayer', 'start_time' => 400.0, 'end_time' => 430.0],
            ['type' => 'sermon', 'title' => 'Luke 15', 'start_time' => 600.0, 'end_time' => 2200.0],
        ];
        $after = [
            ['type' => 'welcome', 'title' => 'Welcome', 'start_time' => 0.0, 'end_time' => 120.0],
            ['type' => 'prayer', 'title' => 'Children', 'start_time' => 130.0, 'end_time' => 400.0],
            ['type' => 'prayer', 'title' => 'Prayer', 'start_time' => 400.0, 'end_time' => 430.0],
            ['type' => 'sermon', 'title' => 'Luke 15:1-10', 'start_time' => 600.0, 'end_time' => 2230.0],
            ['type' => 'song', 'title' => 'Praise', 'start_time' => 2240.0, 'end_time' => 2400.0],
        ];
        $log = $this->redrawRun([$before, $after]);
        $reportPath = "{$this->out}/redraw-changed.json";
        File::ensureDirectoryExists($this->out);

        $this->artisan('structure:ensemble-batch-report', ['runs' => [$log->id], '--report' => $reportPath])
            ->expectsOutputToContain('Redraw changes')
            ->assertSuccessful();

        $redraw = json_decode((string) file_get_contents($reportPath), true)['redraw'];
        $this->assertSame([1, 1], [$redraw['runs_compared'], $redraw['runs_changed']]);
        $byKind = collect($redraw['changes'])->keyBy('change');
        $this->assertSame('short_talk', $byKind['retyped']['before']['type']);
        $this->assertSame('prayer', $byKind['retyped']['after']['type']);
        $this->assertEquals(2200.0, $byKind['moved']['before']['end_time']);
        $this->assertEquals(2230.0, $byKind['moved']['after']['end_time']);
        $this->assertSame('Luke 15', $byKind['retitled']['before']['title']);
        $this->assertSame('Luke 15:1-10', $byKind['retitled']['after']['title']);
        $this->assertNull($byKind['added']['before']);
        $this->assertSame('Praise', $byKind['added']['after']['title']);
        $this->assertSame($log->id, $byKind['added']['run']);
    }

    #[Test]
    public function a_sermon_song_introduction_that_changed_its_end_or_tie_across_identities_is_a_flip(): void
    {
        $log = $this->redrawRun([[['type' => 'welcome', 'start_time' => 0.0, 'end_time' => 120.0]]]);
        $store = app(ServiceArtifactStorage::class);
        $store->putJson($log->processing_id, 'sermon-song-introduction-a', ['identity' => ['part' => null, 'song_start' => 2210.0, 'prompt_version' => 2], 'end' => 2195.0, 'ties_to_sermon' => false]);
        $store->putJson($log->processing_id, 'sermon-song-introduction-b', ['identity' => ['part' => null, 'song_start' => 2210.0, 'prompt_version' => 3], 'end' => 2204.5, 'ties_to_sermon' => true]);
        $store->putJson($log->processing_id, 'sermon-song-introduction-c', ['identity' => ['part' => 0, 'song_start' => 900.0, 'prompt_version' => 2], 'end' => 880.0, 'ties_to_sermon' => false]);
        $store->putJson($log->processing_id, 'sermon-song-introduction-d', ['identity' => ['part' => 0, 'song_start' => 900.0, 'prompt_version' => 3], 'end' => 880.0, 'ties_to_sermon' => false]);
        $reportPath = "{$this->out}/redraw-k16.json";
        File::ensureDirectoryExists($this->out);

        $this->artisan('structure:ensemble-batch-report', ['runs' => [$log->id], '--report' => $reportPath])->assertSuccessful();

        $flips = json_decode((string) file_get_contents($reportPath), true)['redraw']['k16_flips'];
        $this->assertCount(1, $flips);
        $this->assertEquals([$log->id, null, 2210.0], [$flips[0]['run'], $flips[0]['part'], $flips[0]['song_start']]);
        $this->assertEquals(['end' => 2195.0, 'ties_to_sermon' => false], $flips[0]['before']);
        $this->assertEquals(['end' => 2204.5, 'ties_to_sermon' => true], $flips[0]['after']);
    }

    /**
     * A run whose ensemble bank holds one attempt per list of sections.
     *
     * @param  list<list<array<string, mixed>>>  $attempts
     */
    private function redrawRun(array $attempts): MediaProcessingLog
    {
        return MediaProcessingLog::factory()->livestream()->pending()->create([
            'processing_metadata' => [
                'service_structure_ensemble' => array_map(static fn (array $sections, int $index): array => [
                    'attempt_id' => "attempt-{$index}",
                    'started_at' => now()->addMinutes($index)->toIso8601String(),
                    'composition' => ['structure' => ['sections' => $sections]],
                ], $attempts, array_keys($attempts)),
            ],
        ]);
    }

    /** Four identical drafts, optionally followed by another speech section. */
    private function agreedRun(float $talkEnd, bool $prayer, string $neighbourType = 'prayer'): MediaProcessingLog
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'church_service_id' => ChurchService::factory()->create()->id,
        ]);
        $this->storeInputs($log);
        $draw = ServiceStructure::fromSections(array_values(array_filter([
            $this->section(['type' => 'welcome', 'start_time' => 0.0, 'end_time' => 120.0]),
            $this->section(['type' => 'short_talk', 'start_time' => 130.0, 'end_time' => $talkEnd]),
            $prayer ? $this->section(['type' => $neighbourType, 'start_time' => $talkEnd, 'end_time' => 415.0]) : null,
            $this->section(['type' => 'bible_reading', 'start_time' => 420.0, 'end_time' => 590.0, 'reading_reference' => 'Luke 15:1-10']),
            $this->section(['type' => 'sermon', 'start_time' => 600.0, 'end_time' => 2200.0, 'sermon_reference' => 'Luke 15:1-10']),
            $this->section(['type' => 'song', 'start_time' => 2210.0, 'end_time' => 2400.0]),
        ])), model: 'mock');
        MockServiceStructureService::useStructureSequence($draw, $draw, $draw, $draw);

        $this->handleJob(
            new DetectServiceStructure($log),
            app(ServiceStructureInterface::class),
            app(SilenceSnapService::class),
            app(ServiceStructureValidator::class),
            app(ServiceSectionSyncService::class),
            app(SermonCandidateConfidenceService::class),
        );

        return $log->fresh();
    }

    private function loopedReadingRun(): MediaProcessingLog
    {
        $this->operatorId = User::factory()->admin()->create()->id;
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'church_service_id' => ChurchService::factory()->create()->id,
        ]);
        $opening = 'Our reading this morning is from Luke chapter fifteen verses one to ten.';
        $this->storeInputs($log, [
            ['start' => 0.0, 'end' => 120.0, 'text' => 'Good morning everyone and a very warm welcome.'],
            ['start' => 130.0, 'end' => 400.0, 'text' => 'A word for the children before they go out.'],
            ['start' => 420.0, 'end' => 430.0, 'text' => $opening],
            ['start' => 430.0, 'end' => 585.0, 'text' => 'Now the tax collectors and sinners were all gathering round to hear Jesus. This is the word of the Lord.'],
            ['start' => 588.0, 'end' => 598.0, 'text' => $opening],
            ['start' => 600.0, 'end' => 2200.0, 'text' => 'Please turn with me to our passage.'],
            ['start' => 2210.0, 'end' => 2400.0, 'text' => 'Praise my soul the King of heaven.'],
        ]);
        $draw = ServiceStructure::fromSections([
            $this->section(['type' => 'welcome', 'start_time' => 0.0, 'end_time' => 120.0]),
            $this->section(['type' => 'short_talk', 'start_time' => 130.0, 'end_time' => 400.0]),
            $this->section(['type' => 'bible_reading', 'start_time' => 420.0, 'end_time' => 600.0, 'reading_reference' => 'Luke 15:1-10']),
            $this->section(['type' => 'sermon', 'start_time' => 600.0, 'end_time' => 2200.0, 'sermon_reference' => 'Luke 15:1-10']),
            $this->section(['type' => 'song', 'start_time' => 2210.0, 'end_time' => 2400.0]),
        ], model: 'mock');
        MockServiceStructureService::useStructureSequence($draw, $draw, $draw, $draw);

        $this->handleJob(
            new DetectServiceStructure($log),
            app(ServiceStructureInterface::class),
            app(SilenceSnapService::class),
            app(ServiceStructureValidator::class),
            app(ServiceSectionSyncService::class),
            app(SermonCandidateConfidenceService::class),
        );

        return $log->fresh();
    }

    /**
     * 949's shape in canary 12: two drafts run the sermon from the leader's introduction through a
     * reading; two have the reading on its own and the sermon after it.
     */
    private function interruptedSermonRun(): MediaProcessingLog
    {
        $this->operatorId = User::factory()->admin()->create()->id;
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'church_service_id' => ChurchService::factory()->create()->id,
        ]);
        $this->storeInputs($log);
        $merged = ServiceStructure::fromSections([
            $this->section(['type' => 'welcome', 'start_time' => 0.0, 'end_time' => 120.0]),
            $this->section(['type' => 'short_talk', 'start_time' => 130.0, 'end_time' => 400.0]),
            $this->section(['type' => 'sermon', 'start_time' => 420.0, 'end_time' => 2200.0, 'sermon_reference' => 'Luke 15:1-10']),
            $this->section(['type' => 'song', 'start_time' => 2210.0, 'end_time' => 2400.0]),
        ], model: 'mock');
        $separate = ServiceStructure::fromSections([
            $this->section(['type' => 'welcome', 'start_time' => 0.0, 'end_time' => 120.0]),
            $this->section(['type' => 'short_talk', 'start_time' => 130.0, 'end_time' => 400.0]),
            $this->section(['type' => 'bible_reading', 'start_time' => 420.0, 'end_time' => 590.0, 'reading_reference' => 'Luke 15:1-10']),
            $this->section(['type' => 'sermon', 'start_time' => 600.0, 'end_time' => 2200.0, 'sermon_reference' => 'Luke 15:1-10']),
            $this->section(['type' => 'song', 'start_time' => 2210.0, 'end_time' => 2400.0]),
        ], model: 'mock');
        MockServiceStructureService::useStructureSequence($merged, $merged, $separate, $separate);

        $this->handleJob(
            new DetectServiceStructure($log),
            app(ServiceStructureInterface::class),
            app(SilenceSnapService::class),
            app(ServiceStructureValidator::class),
            app(ServiceSectionSyncService::class),
            app(SermonCandidateConfidenceService::class),
        );

        return $log->fresh();
    }

    /**
     * 1148: Revelation 5 is read at 52:48 and the preacher carries on to 1:00:25. Answered as an
     * item of its own inside the sermon, it kept only the sermon before it and lost the rest; the
     * sermon-start rule decides where a sermon begins, never that its end is dropped.
     */
    #[Test]
    public function a_reading_answered_inside_a_sermon_keeps_the_sermon_after_it(): void
    {
        $log = $this->sermonInPartsRun(withReading: true);
        $this->artisan('structure:ensemble-export-questions', ['runs' => [$log->id], '--out' => $this->out])->assertSuccessful();
        $map = json_decode((string) file_get_contents("{$this->out}/answers-map.json"), true)['items'];
        $answers = [];
        foreach ($map as $id => $item) {
            $answers[] = ['question_id' => $id, 'choice' => $item['type'] === 'short_talk' ? 'none' : 'alt0', 'choice_label' => '', 'note' => 'One sermon in parts, with a reading in it.'];
        }
        file_put_contents("{$this->out}/answers.json", json_encode($answers));

        $this->artisan('structure:ensemble-apply-answers', ['export' => $this->out, 'answers' => "{$this->out}/answers.json", '--operator' => (string) $this->operatorId, '--execute' => true])
            ->expectsOutputToContain('0 failed')
            ->assertSuccessful();

        $sections = $log->fresh()->serviceSections()->orderBy('start_time')->get();
        $this->assertCount(1, $sections->where('section_type', ServiceSectionType::Sermon));
        $this->assertTrue(
            $sections->contains(static fn ($section): bool => (float) $section->start_time <= 1901.0 && (float) $section->end_time >= 2199.0
                && in_array($section->section_type, [ServiceSectionType::Sermon, ServiceSectionType::Other], true)),
            'the sermon after the reading is kept',
        );
    }

    private function sermonInPartsRun(bool $withReading = false): MediaProcessingLog
    {
        $this->operatorId = User::factory()->admin()->create()->id;
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'church_service_id' => ChurchService::factory()->create()->id,
        ]);
        $this->storeInputs($log);
        $inParts = ServiceStructure::fromSections([
            $this->section(['type' => 'welcome', 'start_time' => 0.0, 'end_time' => 120.0]),
            $this->section(['type' => 'sermon', 'start_time' => 420.0, 'end_time' => 1300.0, 'title' => 'Joseph']),
            $this->section(['type' => 'song', 'start_time' => 1300.0, 'end_time' => 1500.0]),
            ...($withReading ? [
                $this->section(['type' => 'sermon', 'start_time' => 1500.0, 'end_time' => 1800.0, 'title' => 'Judah']),
                $this->section(['type' => 'bible_reading', 'start_time' => 1800.0, 'end_time' => 1900.0, 'title' => 'Revelation 5', 'reading_reference' => 'Revelation 5']),
                $this->section(['type' => 'sermon', 'start_time' => 1900.0, 'end_time' => 2200.0, 'title' => 'The Lion of Judah']),
            ] : [
                $this->section(['type' => 'sermon', 'start_time' => 1500.0, 'end_time' => 2200.0, 'title' => 'Judah']),
            ]),
            $this->section(['type' => 'song', 'start_time' => 2210.0, 'end_time' => 2400.0]),
        ], model: 'mock');
        $talkThenSermon = ServiceStructure::fromSections([
            $this->section(['type' => 'welcome', 'start_time' => 0.0, 'end_time' => 120.0]),
            $this->section(['type' => 'short_talk', 'start_time' => 420.0, 'end_time' => 1300.0, 'title' => 'Joseph']),
            $this->section(['type' => 'song', 'start_time' => 1300.0, 'end_time' => 1500.0]),
            $this->section(['type' => 'sermon', 'start_time' => 1500.0, 'end_time' => 2200.0, 'title' => 'Judah']),
            $this->section(['type' => 'song', 'start_time' => 2210.0, 'end_time' => 2400.0]),
        ], model: 'mock');
        // The two drafts in parts disagree on the last part (1148: one ends it 87 s early, before
        // the closing hymn's introduction), so only the answered sermon carries it.
        $inPartsShorterEnd = $withReading ? ServiceStructure::fromSections([
            ...array_map(
                fn (ServiceStructureSection $section): ServiceStructureSection => $section->startTime === 1900.0
                    ? $section->withTimes(1900.0, 2050.0)
                    : $section,
                $inParts->sections,
            ),
            $this->section(['type' => 'other', 'start_time' => 2060.0, 'end_time' => 2080.0, 'title' => 'Introducing the hymn']),
        ], model: 'mock') : $inParts;
        MockServiceStructureService::useStructureSequence($inParts, $inPartsShorterEnd, $talkThenSermon, $talkThenSermon);
        // Decoded edges, so the probes compare planned cuts (the test audio cannot be decoded).
        $this->bankNoWordOutputEdges($log);

        $this->handleJob(
            new DetectServiceStructure($log),
            app(ServiceStructureInterface::class),
            app(SilenceSnapService::class),
            app(ServiceStructureValidator::class),
            app(ServiceSectionSyncService::class),
            app(SermonCandidateConfidenceService::class),
        );

        return $log->fresh();
    }

    private function talkThroughReadingRun(): MediaProcessingLog
    {
        $this->operatorId = User::factory()->admin()->create()->id;
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'church_service_id' => ChurchService::factory()->create()->id,
        ]);
        $this->storeInputs($log);
        $merged = ServiceStructure::fromSections([
            $this->section(['type' => 'welcome', 'start_time' => 0.0, 'end_time' => 120.0]),
            $this->section(['type' => 'short_talk', 'start_time' => 130.0, 'end_time' => 640.0]),
            $this->section(['type' => 'song', 'start_time' => 650.0, 'end_time' => 900.0]),
            $this->section(['type' => 'sermon', 'start_time' => 910.0, 'end_time' => 2200.0, 'sermon_reference' => 'Luke 15:1-10']),
        ], model: 'mock');
        $separate = ServiceStructure::fromSections([
            $this->section(['type' => 'welcome', 'start_time' => 0.0, 'end_time' => 120.0]),
            $this->section(['type' => 'short_talk', 'start_time' => 130.0, 'end_time' => 400.0]),
            $this->section(['type' => 'bible_reading', 'start_time' => 400.0, 'end_time' => 520.0, 'reading_reference' => 'Deuteronomy 6:1-9']),
            $this->section(['type' => 'song', 'start_time' => 650.0, 'end_time' => 900.0]),
            $this->section(['type' => 'sermon', 'start_time' => 910.0, 'end_time' => 2200.0, 'sermon_reference' => 'Luke 15:1-10']),
        ], model: 'mock');
        MockServiceStructureService::useStructureSequence($merged, $merged, $separate, $separate);

        $this->handleJob(
            new DetectServiceStructure($log),
            app(ServiceStructureInterface::class),
            app(SilenceSnapService::class),
            app(ServiceStructureValidator::class),
            app(ServiceSectionSyncService::class),
            app(SermonCandidateConfidenceService::class),
        );

        return $log->fresh();
    }

    /**
     * Canary 15, 1364: an item some drafts left out could be its own item or part of the next,
     * and either was fine, but the page offered only keep or remove.
     */
    #[Test]
    public function a_question_about_whether_an_item_is_there_offers_either(): void
    {
        $this->operatorId = User::factory()->admin()->create()->id;
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'church_service_id' => ChurchService::factory()->create()->id,
        ]);
        $this->storeInputs($log);
        $draw = fn (bool $withSong): ServiceStructure => ServiceStructure::fromSections(array_values(array_filter([
            $this->section(['type' => 'welcome', 'start_time' => 0.0, 'end_time' => 120.0]),
            $this->section(['type' => 'short_talk', 'start_time' => 130.0, 'end_time' => 400.0]),
            $withSong ? $this->section(['type' => 'song', 'start_time' => 401.0, 'end_time' => 418.0]) : null,
            $this->section(['type' => 'bible_reading', 'start_time' => 420.0, 'end_time' => 590.0, 'reading_reference' => 'Luke 15:1-10']),
            $this->section(['type' => 'sermon', 'start_time' => 600.0, 'end_time' => 2200.0, 'sermon_reference' => 'Luke 15:1-10']),
            $this->section(['type' => 'song', 'start_time' => 2210.0, 'end_time' => 2400.0]),
        ])), model: 'mock');
        MockServiceStructureService::useStructureSequence($draw(true), $draw(true), $draw(false), $draw(false));
        $this->handleJob(
            new DetectServiceStructure($log),
            app(ServiceStructureInterface::class),
            app(SilenceSnapService::class),
            app(ServiceStructureValidator::class),
            app(ServiceSectionSyncService::class),
            app(SermonCandidateConfidenceService::class),
        );

        $this->artisan('structure:ensemble-export-questions', ['runs' => [$log->id], '--out' => $this->out])
            ->assertSuccessful();

        $items = json_decode((string) file_get_contents("{$this->out}/answers-map.json"), true)['items'];
        $presence = collect($items)->first(fn (array $item): bool => $item['type'] === 'song' && ! $item['decided']);

        $this->assertNotNull($presence);
        $this->assertArrayHasKey('none', $presence['answers']);
        $this->assertSame(['kind' => 'accept', 'slot' => null], $presence['answers']['either'] ?? null);
    }

    /**
     * Full pass 2026-10-11, runs 958 and 974: two versions differed only in their order-of-service
     * link, and their labels read identically, so the operator could not see what they chose.
     */
    #[Test]
    public function versions_that_differ_in_their_order_of_service_link_say_so(): void
    {
        $this->operatorId = User::factory()->admin()->create()->id;
        $service = ChurchService::factory()->create();
        $item = ChurchServiceItem::factory()->create(['church_service_id' => $service->id]);
        $log = MediaProcessingLog::factory()->livestream()->pending()->create(['church_service_id' => $service->id]);
        $this->storeInputs($log);
        $draw = fn (?int $link): ServiceStructure => ServiceStructure::fromSections([
            $this->section(['type' => 'welcome', 'start_time' => 0.0, 'end_time' => 120.0]),
            $this->section(['type' => 'short_talk', 'start_time' => 130.0, 'end_time' => 400.0]),
            $this->section(['type' => 'bible_reading', 'start_time' => 420.0, 'end_time' => 590.0, 'reading_reference' => 'Luke 15:1-10']),
            $this->section(['type' => 'sermon', 'start_time' => 600.0, 'end_time' => 2200.0, 'sermon_reference' => 'Luke 15:1-10']),
            $this->section(['type' => 'song', 'start_time' => 2210.0, 'end_time' => 2400.0, 'title' => 'Praise My Soul', 'song_title' => 'Praise My Soul', 'oos_item_id' => $link]),
        ], model: 'mock');
        MockServiceStructureService::useStructureSequence($draw($item->id), $draw($item->id), $draw(null), $draw(null));
        $this->handleJob(
            new DetectServiceStructure($log),
            app(ServiceStructureInterface::class),
            app(SilenceSnapService::class),
            app(ServiceStructureValidator::class),
            app(ServiceSectionSyncService::class),
            app(SermonCandidateConfidenceService::class),
        );

        $song = collect(app(EnsembleReviewExport::class)->items($log->fresh()))->first(fn (array $item): bool => $item['type'] === 'song' && ! $item['decided']);

        $this->assertNotNull($song);
        $labels = array_column(array_filter($song['options'], fn (array $option): bool => str_starts_with($option[0], 'alt')), 1);
        $this->assertCount(2, array_unique($labels));
        $this->assertContains(true, array_map(fn (string $label): bool => str_contains($label, 'linked to the order of service'), $labels));
        $this->assertContains(true, array_map(fn (string $label): bool => str_contains($label, 'not linked to the order of service'), $labels));
    }

    private function disputedRun(): MediaProcessingLog
    {
        $this->operatorId = User::factory()->admin()->create()->id;
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'church_service_id' => ChurchService::factory()->create()->id,
        ]);
        $this->storeInputs($log);

        // The reading's reference splits two to two (a question); one draft ends the talk 70 s
        // early, which three outvote (a majority decision).
        $draw = fn (string $reading, float $talkEnd): ServiceStructure => ServiceStructure::fromSections([
            $this->section(['type' => 'welcome', 'start_time' => 0.0, 'end_time' => 120.0]),
            $this->section(['type' => 'short_talk', 'start_time' => 130.0, 'end_time' => $talkEnd]),
            $this->section(['type' => 'bible_reading', 'start_time' => 420.0, 'end_time' => 590.0, 'reading_reference' => $reading]),
            $this->section(['type' => 'sermon', 'start_time' => 600.0, 'end_time' => 2200.0, 'sermon_reference' => 'Luke 15:1-10']),
            $this->section(['type' => 'song', 'start_time' => 2210.0, 'end_time' => 2400.0]),
        ], model: 'mock');
        MockServiceStructureService::useStructureSequence(
            $draw('Psalm 23', 400.0),
            $draw('Psalm 23', 400.0),
            $draw('Luke 15:1-10', 400.0),
            $draw('Luke 15:1-10', 330.0),
        );

        $this->handleJob(
            new DetectServiceStructure($log),
            app(ServiceStructureInterface::class),
            app(SilenceSnapService::class),
            app(ServiceStructureValidator::class),
            app(ServiceSectionSyncService::class),
            app(SermonCandidateConfidenceService::class),
        );

        return $log->fresh();
    }

    private function sermonCutFourWaysRun(): MediaProcessingLog
    {
        $this->operatorId = User::factory()->admin()->create()->id;
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'church_service_id' => ChurchService::factory()->create()->id,
        ]);
        $this->storeInputs($log);

        // Two sermon starts by two ends, one draft each, as in 1005: the drafts starting late read
        // a psalm first, and the drafts ending early read a passage after.
        $draw = fn (bool $lateStart, bool $earlyEnd): ServiceStructure => ServiceStructure::fromSections(array_values(array_filter([
            $this->section(['type' => 'welcome', 'start_time' => 0.0, 'end_time' => 120.0]),
            $this->section(['type' => 'short_talk', 'start_time' => 130.0, 'end_time' => 400.0]),
            $lateStart ? $this->section(['type' => 'bible_reading', 'start_time' => 700.0, 'end_time' => 880.0, 'reading_reference' => 'Psalm 87']) : null,
            $this->section(['type' => 'sermon', 'start_time' => $lateStart ? 900.0 : 600.0, 'end_time' => $earlyEnd ? 2000.0 : 2200.0, 'sermon_reference' => 'Psalm 87']),
            $earlyEnd ? $this->section(['type' => 'bible_reading', 'start_time' => 2020.0, 'end_time' => 2080.0, 'reading_reference' => 'Revelation 22:1-5']) : null,
            $this->section(['type' => 'song', 'start_time' => 2210.0, 'end_time' => 2400.0]),
        ])), model: 'mock');
        MockServiceStructureService::useStructureSequence(
            $draw(false, false),
            $draw(true, false),
            $draw(true, true),
            $draw(false, true),
        );

        $this->handleJob(
            new DetectServiceStructure($log),
            app(ServiceStructureInterface::class),
            app(SilenceSnapService::class),
            app(ServiceStructureValidator::class),
            app(ServiceSectionSyncService::class),
            app(SermonCandidateConfidenceService::class),
        );

        return $log->fresh();
    }

    /** @param  list<array{start: float, end: float, text: string}>|null  $cues */
    private function storeInputs(MediaProcessingLog $log, ?array $cues = null): void
    {
        $transcript = ChurchServiceTranscript::fromCues($cues ?? [
            ['start' => 0.0, 'end' => 120.0, 'text' => 'Good morning everyone and a very warm welcome.'],
            ['start' => 130.0, 'end' => 330.0, 'text' => 'A word for the children.'],
            ['start' => 330.0, 'end' => 400.0, 'text' => 'Before they go out.'],
            ['start' => 420.0, 'end' => 590.0, 'text' => 'Our reading is from Luke chapter fifteen.'],
            ['start' => 600.0, 'end' => 2200.0, 'text' => 'Please turn with me to our passage.'],
            ['start' => 2210.0, 'end' => 2400.0, 'text' => 'Praise my soul the King of heaven.'],
        ], 2430.0, ChurchServiceTranscript::SOURCE_MOCK);
        $transcriptPath = "temp/service_transcript_{$log->processing_id}.json";
        Storage::disk('local')->put($transcriptPath, (string) json_encode($transcript));
        $log->putServiceTranscriptPath($transcriptPath);

        $timelinePath = "temp/audio_timeline_{$log->processing_id}.classes.json";
        Storage::disk('local')->put($timelinePath, AudioTimelineFixture::json([], 2430.0));
        $audioPath = "service-audio/{$log->processing_id}.mp3";
        Storage::disk('local')->put($audioPath, 'audio');
        $log->forceFill([
            'audio_timeline_path' => $timelinePath,
            'processing_metadata' => [
                ...($log->fresh()->processing_metadata?->toArray() ?? []),
                ServiceArtifactStorage::METADATA_KEY => [['kind' => 'audio', 'disk' => 'local', 'path' => $audioPath]],
            ],
        ])->save();

        foreach ([[0.0, 430.0], [430.0, 1500.0], [1500.0, 2430.0]] as $index => [$start, $end]) {
            LivestreamSegment::factory()->create([
                'media_processing_log_id' => $log->id,
                'segment_index' => $index,
                'segment_order' => $index,
                'start_time' => $start,
                'end_time' => $end,
                'duration' => $end - $start,
                'classification' => 'speech',
            ]);
        }
    }

    /** @param  array<string, mixed>  $fields */
    private function section(array $fields): ServiceStructureSection
    {
        $section = ServiceStructureSection::fromArray(['confidence' => 0.95, ...$fields]);
        assert($section instanceof ServiceStructureSection);

        return $section;
    }
}
