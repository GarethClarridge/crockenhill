<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Contracts\ServiceStructureInterface;
use App\Data\ChurchServiceTranscript;
use App\Data\ServiceStructure;
use App\Data\ServiceStructureSection;
use App\Jobs\DetectServiceStructure;
use App\Models\ChurchService;
use App\Models\LivestreamSegment;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\User;
use App\Presenters\EnsembleAnswerWording;
use App\Services\ChurchService\ServiceSectionSyncService;
use App\Services\ChurchService\Structure\MockServiceStructureService;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\ChurchService\Structure\SilenceSnapService;
use App\Services\Sermon\SermonCandidateConfidenceService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Storage;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\DuskTestCase;
use Tests\Support\AudioTimelineFixture;

/**
 * Run 1164 (12-10): the operator could not reach a structure question from its section, and could
 * not tell from the button which arrangement they had recorded.
 */
class ChurchServiceStructureQuestionTest extends DuskTestCase
{
    use DatabaseTruncation;

    /** @var list<string> */
    private array $storedFiles = [];

    /** @var list<string> */
    private array $ensembleFiles = [];

    /** @return list<array{int}> */
    public static function twentyRounds(): array
    {
        return array_map(static fn (int $round): array => [$round], range(1, 20));
    }

    protected function tearDown(): void
    {
        MockServiceStructureService::useStructure(null);
        Storage::disk((string) config('media-processing.storage.temp_disk'))->delete($this->storedFiles);

        Storage::disk('public')->delete($this->ensembleFiles);
        parent::tearDown();
    }

    #[Test]
    public function a_flagged_section_leads_to_its_question_and_the_answer_reads_back_as_the_choice_said(): void
    {
        [$service, $log, $reading] = $this->disputedReadingRun();
        $attempt = $log->processing_metadata?->toArray()['service_structure_ensemble'][0];
        $this->ensembleFiles = [$attempt['input_path'], ...array_column($attempt['slots'], 'path')];
        $dispute = collect($attempt['composition']['disputes'] ?? [])
            ->firstWhere('type', 'bible_reading');
        $this->assertIsArray($dispute);
        $anchor = "#ensemble-question-{$log->id}-{$dispute['question_id']}";
        $luke = collect($dispute['alternatives'])->search(static fn (array $alternative): bool => $alternative['section']['reading_reference'] === 'Luke 15:1-10');
        $this->assertIsInt($luke);
        $choice = "{$anchor} [data-ensemble-choice=\"alt{$luke}\"]";

        $this->browse(function (Browser $browser) use ($service, $reading, $anchor, $choice): void {
            $browser->loginAs(User::factory()->crockenhillAdmin()->create())
                ->visit("/admin/services/{$service->id}")
                ->waitFor("#service-section-{$reading->id}")
                ->click("#service-section-{$reading->id} [data-structure-question-link] a")
                ->waitFor($anchor)
                ->assertFragmentIs(ltrim($anchor, '#'))
                ->assertSeeIn($anchor, 'Which passage was read?')
                ->assertPresent("{$anchor} a[href=\"#service-section-{$reading->id}\"]")
                ->assertSeeIn($choice, 'Luke 15:1-10')
                ->assertSeeIn($choice, 'Record a Bible reading “Luke 15:1-10” at 7:00–9:50')
                ->click($choice)
                ->waitForText('Recorded answers (1)')
                ->assertSeeIn('[data-ensemble-recorded]', 'Luke 15:1-10 — record a Bible reading “Luke 15:1-10” at 7:00–9:50');
        });

        $ruling = $log->fresh()?->processing_metadata?->raw['service_structure_ensemble_rulings'][0] ?? null;
        $this->assertIsArray($ruling);
        $this->assertSame('Luke 15:1-10', $ruling['resolution']['sections'][0]['reading_reference']);
        $this->assertSame('Luke 15:1-10 — record a Bible reading “Luke 15:1-10” at 7:00–9:50', EnsembleAnswerWording::recorded($ruling));
    }

    /**
     * The review question redesign: the preview plays from just before the disputed stretch and
     * stops just after it, replays, steps by keyboard, and pauses when the reviewer moves on.
     */
    #[Test]
    #[DataProvider('twentyRounds')]
    public function the_question_plays_only_its_stretch_on_a_narrow_screen_and_pauses_when_skipped(int $round): void
    {
        [$service, $log] = $this->disputedReadingRun();
        $attempt = $log->processing_metadata?->toArray()['service_structure_ensemble'][0];
        $this->ensembleFiles = [$attempt['input_path'], ...array_column($attempt['slots'], 'path')];
        $dispute = collect($attempt['composition']['disputes'] ?? [])->firstWhere('type', 'bible_reading');
        $this->assertIsArray($dispute);
        $anchor = "#ensemble-question-{$log->id}-{$dispute['question_id']}";

        // Ten minutes of silent 8 kHz PCM, archived as the run's service audio.
        $path = 'service-audio/dusk-'.$log->processing_id.'.wav';
        $bytes = 8000 * 620;
        Storage::disk('public')->put($path, 'RIFF'.pack('V', $bytes + 36).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8)
            .'data'.pack('V', $bytes).str_repeat(chr(128), $bytes));
        $this->ensembleFiles[] = $path;
        $metadata = $log->processing_metadata?->toArray() ?? [];
        $metadata['service_artifacts'][] = ['kind' => 'audio', 'disk' => 'public', 'path' => $path];
        $log->forceFill(['processing_metadata' => $metadata])->save();
        $audio = "document.querySelector('{$anchor} audio')";

        $this->browse(function (Browser $browser) use ($service, $anchor, $audio): void {
            $browser->resize(390, 844)->loginAs(User::factory()->crockenhillAdmin()->create())
                ->visit("/admin/services/{$service->id}{$anchor}")
                ->waitFor("{$anchor} [data-ensemble-play=\"whole\"]")
                ->assertSeeIn($anchor, 'recording 6:55–9:55')
                ->click("{$anchor} [data-ensemble-play=\"whole\"]")
                ->waitUntil("!{$audio}.paused && {$audio}.currentTime >= 415 && {$audio}.currentTime < 420");
            // Near the preview's end (9:55, five seconds after the section), playback stops on its own.
            $browser->script("{$audio}.currentTime = 592");
            $browser->waitUntil("{$audio}.paused && {$audio}.currentTime >= 594.5 && {$audio}.currentTime < 596.5", 15);

            // Each question has its own listening controls. Replay must restart this preview at 6:55.
            // Seeking back from the end can outlast Dusk's default five-second wait in CI.
            $browser->with($anchor, static function (Browser $question): void {
                $question->press('Replay');
            });
            $browser->waitUntil("!{$audio}.paused && !{$audio}.seeking && {$audio}.currentTime >= 415 && {$audio}.currentTime < 420", 15);

            [$beforeStep] = $browser->script("return {$audio}.currentTime");
            $browser->keys("{$anchor} [aria-label=\"Back 5 seconds\"]", '{enter}')
                ->waitUntil("!{$audio}.seeking && {$audio}.currentTime >= ({$beforeStep} - 5.5) && {$audio}.currentTime < ({$beforeStep} - 2.5)");
            $browser->with($anchor, static function (Browser $question): void {
                $question->press('Skip for now without saving');
            });
            $browser->waitUntil("{$audio}.paused")
                ->waitForText('Skipped for this visit. Nothing was saved, so it stays on your list.')
                ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
        });

        $this->assertSame([], $log->fresh()?->processing_metadata?->toArray()['service_structure_ensemble_rulings'] ?? []);
    }

    /**
     * The service page refreshes itself while a run is processing, and a press during a refresh was
     * lost because the button was disabled (#1455). The refresh is held open here, so the press
     * always lands inside it.
     */
    #[Test]
    #[DataProvider('twentyRounds')]
    public function a_question_can_be_skipped_while_the_page_is_refreshing(int $round): void
    {
        [$service, $log] = $this->disputedReadingRun();
        $attempt = $log->processing_metadata?->toArray()['service_structure_ensemble'][0];
        $this->ensembleFiles = [$attempt['input_path'], ...array_column($attempt['slots'], 'path')];
        $dispute = collect($attempt['composition']['disputes'] ?? [])->firstWhere('type', 'bible_reading');
        $this->assertIsArray($dispute);
        $anchor = "#ensemble-question-{$log->id}-{$dispute['question_id']}";

        $this->browse(function (Browser $browser) use ($service, $anchor): void {
            $browser->loginAs(User::factory()->crockenhillAdmin()->create())
                ->visit("/admin/services/{$service->id}")
                ->waitForTextIn($anchor, 'Skip for now without saving');
            $this->holdLivewireRequests($browser, '$refresh');
            $browser->script("Livewire.find(document.querySelector('{$anchor}').closest('[wire\\\\:id]').getAttribute('wire:id')).\$refresh().then(() => window.refreshApplied = true)");
            $browser->waitUntil('window.heldRequests.length > 0');

            $browser->with($anchor, static function (Browser $question): void {
                $question->press('Skip for now without saving');
            });
            $browser->waitForText('Skipped for this visit. Nothing was saved, so it stays on your list.')
                ->assertScript('window.heldRequests.length > 0');

            $this->releaseLivewireRequests($browser);
            $browser->waitUntil('window.refreshApplied === true')
                ->assertSeeIn($anchor, 'Return to this question');
        });
    }

    #[Test]
    public function a_button_with_a_livewire_action_is_disabled_while_that_action_runs(): void
    {
        [$service, $log] = $this->disputedReadingRun();
        $attempt = $log->processing_metadata?->toArray()['service_structure_ensemble'][0];
        $this->ensembleFiles = [$attempt['input_path'], ...array_column($attempt['slots'], 'path')];
        $button = '[wire\\:click="startEditingOrderOfService"]';

        $this->browse(function (Browser $browser) use ($service, $button): void {
            $browser->loginAs(User::factory()->crockenhillAdmin()->create())
                ->visit("/admin/services/{$service->id}")
                ->waitFor($button)
                ->assertButtonEnabled($button);
            $this->holdLivewireRequests($browser, 'startEditingOrderOfService');

            $browser->click($button)
                ->waitUntil('window.heldRequests.length > 0')
                ->assertButtonDisabled($button);

            $this->releaseLivewireRequests($browser);
            $browser->waitForText('Save plan');
        });
    }

    /** Hold every Livewire request that calls the given method until it is released. */
    private function holdLivewireRequests(Browser $browser, string $method): void
    {
        $browser->script(sprintf(<<<'JS'
            window.heldRequests = [];
            window.unheldFetch = window.fetch;
            window.fetch = (uri, options) => String(options?.body).includes(%s)
                ? new Promise((resolve) => window.heldRequests.push(() => resolve(window.unheldFetch(uri, options))))
                : window.unheldFetch(uri, options);
        JS, json_encode('"'.$method.'"', JSON_THROW_ON_ERROR)));
    }

    /** Let the held requests go, and hold no more. */
    private function releaseLivewireRequests(Browser $browser): void
    {
        $browser->script(<<<'JS'
            window.fetch = window.unheldFetch;
            window.heldRequests.splice(0).forEach((release) => release());
        JS);
    }

    /**
     * A 2–2 split on the reading's reference, as DetectServiceStructureTest's fixture.
     *
     * @return array{0: ChurchService, 1: MediaProcessingLog, 2: ServiceSection}
     */
    private function disputedReadingRun(): array
    {
        config([
            // Match the Dusk web process even if the calling shell inherited historic storage.
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.service_artifact_disk' => 'public',
            'media-processing.service_structure.detector' => 'mock',
            'media-processing.service_structure.mode' => 'primary',
        ]);
        $service = ChurchService::factory()->create();
        $log = MediaProcessingLog::factory()->livestream()->pending()->create(['church_service_id' => $service->id]);
        $disk = Storage::disk((string) config('media-processing.storage.temp_disk'));

        $transcriptPath = 'temp/service_transcript_'.$log->processing_id.'.json';
        $disk->put($transcriptPath, (string) json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 120.0, 'text' => 'Good morning everyone and a very warm welcome.'],
            ['start' => 420.0, 'end' => 590.0, 'text' => 'Our reading is from Joshua chapter one.'],
            ['start' => 600.0, 'end' => 2200.0, 'text' => 'Please turn with me to our passage.'],
            ['start' => 2210.0, 'end' => 2400.0, 'text' => 'Praise my soul the King of heaven.'],
        ], 2430.0, ChurchServiceTranscript::SOURCE_MOCK)));
        $log->putServiceTranscriptPath($transcriptPath);

        $timelinePath = 'temp/audio_timeline_'.$log->processing_id.'.classes.json';
        $disk->put($timelinePath, AudioTimelineFixture::json([], 2430.0));
        $log->forceFill(['audio_timeline_path' => $timelinePath])->save();
        $this->storedFiles = [$transcriptPath, $timelinePath];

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

        $draws = [
            $this->structure('Psalm 23'),
            $this->structure('Luke 15:1-10'),
        ];
        MockServiceStructureService::useStructureSequence(...$draws, ...$draws);

        (new DetectServiceStructure($log->fresh()))->handle(
            app(ServiceStructureInterface::class),
            app(SilenceSnapService::class),
            app(ServiceStructureValidator::class),
            app(ServiceSectionSyncService::class),
            app(SermonCandidateConfidenceService::class),
        );

        $reading = ServiceSection::query()->where('media_processing_log_id', $log->id)->where('section_type', 'bible_reading')->sole();

        return [$service, $log->fresh(), $reading];
    }

    private function structure(string $readingReference): ServiceStructure
    {
        $section = static fn (array $attributes): ServiceStructureSection => ServiceStructureSection::fromArray([...$attributes, 'confidence' => 0.95])
            ?? throw new \LogicException('Invalid fixture section');

        return ServiceStructure::fromSections([
            $section(['type' => 'welcome', 'start_time' => 0.0, 'end_time' => 120.0]),
            $section(['type' => 'bible_reading', 'start_time' => 420.0, 'end_time' => 590.0, 'reading_reference' => $readingReference]),
            $section(['type' => 'sermon', 'start_time' => 600.0, 'end_time' => 2200.0, 'sermon_reference' => 'Luke 15:1-10']),
            $section(['type' => 'song', 'start_time' => 2210.0, 'end_time' => 2400.0]),
        ], model: 'mock');
    }
}
