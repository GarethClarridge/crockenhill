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

    protected function tearDown(): void
    {
        MockServiceStructureService::useStructure(null);
        Storage::disk((string) config('media-processing.storage.temp_disk'))->delete($this->storedFiles);

        Storage::disk('public')->delete($this->ensembleFiles);
        parent::tearDown();
    }

    #[Test]
    public function a_flagged_section_leads_to_its_question_and_the_answer_reads_back_as_the_button_said(): void
    {
        [$service, $log, $reading] = $this->disputedReadingRun();
        $attempt = $log->processing_metadata?->toArray()['service_structure_ensemble'][0];
        $this->ensembleFiles = [$attempt['input_path'], ...array_column($attempt['slots'], 'path')];
        $dispute = collect($attempt['composition']['disputes'] ?? [])
            ->firstWhere('type', 'bible_reading');
        $this->assertIsArray($dispute);
        $anchor = "#ensemble-question-{$log->id}-{$dispute['question_id']}";
        $luke = collect($dispute['alternatives'])->first(static fn (array $alternative): bool => $alternative['section']['reading_reference'] === 'Luke 15:1-10');
        $this->assertIsArray($luke);
        $choice = "{$anchor} [data-ensemble-choice=\"choose-{$luke['slots'][0]}\"]";
        $promised = EnsembleAnswerWording::choose($dispute, $luke['section']);

        $this->browse(function (Browser $browser) use ($service, $reading, $anchor, $choice, $promised): void {
            $browser->loginAs(User::factory()->crockenhillAdmin()->create())
                ->visit("/admin/services/{$service->id}")
                ->waitFor("#service-section-{$reading->id}")
                ->click("#service-section-{$reading->id} [data-structure-question-link] a")
                ->waitFor($anchor)
                ->assertFragmentIs(ltrim($anchor, '#'))
                ->assertSeeIn($anchor, 'Bible Reading')
                ->assertPresent("{$anchor} a[href=\"#service-section-{$reading->id}\"]")
                ->assertSeeIn($choice, $promised)
                ->click($choice)
                ->waitForText('Recorded answers (1)')
                ->assertSeeIn('[data-ensemble-recorded]', $promised);
        });

        $ruling = $log->fresh()?->processing_metadata?->raw['service_structure_ensemble_rulings'][0] ?? null;
        $this->assertIsArray($ruling);
        $this->assertSame('Luke 15:1-10', $ruling['resolution']['sections'][0]['reading_reference']);
        $this->assertSame($promised, EnsembleAnswerWording::recorded($ruling));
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
