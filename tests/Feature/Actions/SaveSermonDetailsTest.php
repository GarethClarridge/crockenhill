<?php

declare(strict_types=1);

namespace Tests\Feature\Actions;

use App\Actions\FlagPublishedReferenceContradictsSermon;
use App\Actions\QueueScriptureEnrichment;
use App\Actions\SaveSermonDetails;
use App\Enums\PreacherSource;
use App\Enums\SermonReferenceProvenance;
use App\Enums\SermonService;
use App\Enums\SermonTitleProvenance;
use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\ScripturePassage;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Services\Preacher\PreacherResolutionService;
use App\Services\Processing\SermonIdentitySyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SaveSermonDetailsTest extends TestCase
{
    use RefreshDatabase;

    private SaveSermonDetails $action;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->forgetInstance(SaveSermonDetails::class);
        $this->action = app(SaveSermonDetails::class);
    }

    #[Test]
    public function changing_the_reference_marks_it_curated(): void
    {
        $old = ScripturePassage::factory()->create(['normalized_reference' => '3 John 1:10-11']);
        $correct = ScripturePassage::factory()->create(['normalized_reference' => '2 John 1:10-11']);
        $sermon = Sermon::factory()->create(['reference' => '3 John 1:10-11', 'scripture_passage_id' => $old->id]);
        $this->mock(QueueScriptureEnrichment::class)->shouldReceive('dispatch')->once();
        $this->action = app(SaveSermonDetails::class);
        $this->action->execute($sermon, $this->validData(['reference' => '2 John 1:10-11', 'partialRecording' => true]));
        $sermon->refresh();
        $this->assertSame('curated', $sermon->reference_provenance?->value);
        $this->assertSame($correct->id, $sermon->scripture_passage_id);
        $this->assertSame(['2 John'], $sermon->scriptureFilters()->pluck('bible_book')->all());
        $this->assertTrue($sermon->partial_recording);
    }

    #[Test]
    public function editing_other_fields_leaves_a_blank_reference_fillable_by_analysis(): void
    {
        $sermon = Sermon::factory()->create(['reference' => null, 'reference_provenance' => null]);
        $this->mock(QueueScriptureEnrichment::class)->shouldReceive('dispatch')->never();
        $this->action = app(SaveSermonDetails::class);

        $this->action->execute($sermon, $this->validData(['title' => 'Edited title', 'reference' => null]));

        $sermon->refresh();
        $this->assertSame('Edited title', $sermon->title);
        $this->assertNull($sermon->reference);
        $this->assertNull($sermon->reference_provenance);
        $this->assertTrue($sermon->referenceMayBeFilledByAnalysis());
    }

    #[Test]
    public function editing_other_fields_keeps_an_ai_reference_provenance(): void
    {
        $sermon = Sermon::factory()->create([
            'reference' => 'John 3:16', 'reference_provenance' => SermonReferenceProvenance::AiAnalysis,
        ]);
        $this->mock(QueueScriptureEnrichment::class)->shouldReceive('dispatch')->never();
        $this->action = app(SaveSermonDetails::class);

        $this->action->execute($sermon, $this->validData(['title' => 'Edited title', 'reference' => 'John 3:16']));

        $sermon->refresh();
        $this->assertSame('Edited title', $sermon->title);
        $this->assertSame('John 3:16', $sermon->reference);
        $this->assertSame(SermonReferenceProvenance::AiAnalysis, $sermon->reference_provenance);
    }

    #[Test]
    #[TestWith([null])]
    #[TestWith(['ai_analysis'])]
    #[TestWith(['curated'])]
    #[TestWith(['generated'])]
    public function unchanged_editor_save_preserves_reference_provenance(?string $provenance): void
    {
        $sermon = Sermon::factory()->create(['reference' => 'John 3:16', 'reference_provenance' => $provenance]);
        $this->mock(QueueScriptureEnrichment::class)->shouldReceive('dispatch')->never();
        $this->action = app(SaveSermonDetails::class);

        $this->action->execute($sermon, $this->validData(['reference' => 'John 3:16']));

        $this->assertSame($provenance, $sermon->refresh()->reference_provenance?->value);
    }

    #[Test]
    #[TestWith([null])]
    #[TestWith([''])]
    public function clearing_a_reference_marks_it_curated(?string $reference): void
    {
        $sermon = Sermon::factory()->create(['reference' => 'John 3:16', 'reference_provenance' => SermonReferenceProvenance::AiAnalysis]);
        $this->mock(QueueScriptureEnrichment::class)->shouldReceive('dispatch')->never();
        $this->action = app(SaveSermonDetails::class);

        $this->action->execute($sermon, $this->validData(['reference' => $reference]));

        $sermon->refresh();
        $this->assertSame($reference === '' ? null : $reference, $sermon->reference);
        $this->assertSame(SermonReferenceProvenance::Curated, $sermon->reference_provenance);
        $this->assertFalse($sermon->referenceMayBeFilledByAnalysis());
        $this->assertNull($sermon->scripture_passage_id);
        $this->assertSame(0, $sermon->scriptureFilters()->count());
    }

    #[Test]
    #[TestWith(['John 3:16'])]
    #[TestWith([null])]
    public function correct_reference_marks_an_unchanged_value_curated(?string $reference): void
    {
        $sermon = Sermon::factory()->create(['reference' => $reference, 'reference_provenance' => null]);
        $this->mock(QueueScriptureEnrichment::class)->shouldReceive('dispatch')->never();
        $this->action = app(SaveSermonDetails::class);

        $this->action->correctReference($sermon, $reference, false);

        $sermon->refresh();
        $this->assertSame($reference === '' ? null : $reference, $sermon->reference);
        $this->assertSame(SermonReferenceProvenance::Curated, $sermon->reference_provenance);
        $this->assertFalse($sermon->referenceMayBeFilledByAnalysis());
    }

    #[Test]
    public function a_reference_only_correction_keeps_preacher_review_and_other_editorial_details(): void
    {
        $sermon = Sermon::factory()->create([
            'reference' => '3 John 1:10-11', 'preacher_source' => PreacherSource::Default,
            'needs_preacher_review' => true, 'title' => 'Curated title', 'title_provenance' => 'curated',
        ]);
        $before = $sermon->refresh()->getRawOriginal();
        $this->mock(QueueScriptureEnrichment::class)->shouldReceive('dispatch')->once();
        $this->action = app(SaveSermonDetails::class);
        $this->action->correctReference($sermon, '2 John 1:10-11', true);
        $sermon->refresh();
        $this->assertSame('2 John 1:10-11', $sermon->reference);
        $this->assertSame('curated', $sermon->reference_provenance?->value);
        $this->assertTrue($sermon->partial_recording);
        $this->assertSame(['2 John'], $sermon->scriptureFilters()->pluck('bible_book')->all());
        foreach (['title', 'title_provenance', 'slug', 'series', 'preacher', 'preacher_id', 'preacher_source', 'needs_preacher_review'] as $field) {
            $this->assertSame($before[$field], $sermon->getRawOriginal($field), $field);
        }
    }

    /** X18: a title changed by hand is kept by analysis and by a historic replacement. */
    #[Test]
    #[TestWith([null])]
    #[TestWith(['generated'])]
    #[TestWith(['ai_analysis'])]
    #[TestWith(['curated'])]
    public function changing_the_title_marks_it_curated(?string $provenance): void
    {
        $sermon = Sermon::factory()->create(['title' => 'Morning Sermon', 'title_provenance' => $provenance]);

        $this->action->execute($sermon, $this->validData(['title' => 'A title typed by hand']));

        $sermon->refresh();
        $this->assertSame('A title typed by hand', $sermon->title);
        $this->assertSame(SermonTitleProvenance::Curated, $sermon->title_provenance);
        $this->assertFalse($sermon->titleMayBeReplacedByAnalysis());
    }

    #[Test]
    #[TestWith([null])]
    #[TestWith(['generated'])]
    #[TestWith(['ai_analysis'])]
    #[TestWith(['curated'])]
    public function an_editor_save_that_leaves_the_title_untouched_leaves_its_provenance_untouched(?string $provenance): void
    {
        $sermon = Sermon::factory()->create(['title' => 'Morning Sermon', 'title_provenance' => $provenance]);
        $replaceable = $sermon->titleMayBeReplacedByAnalysis();

        $this->action->execute($sermon, $this->validData(['title' => ' Morning Sermon ', 'series' => 'Another series']));

        $sermon->refresh();
        $this->assertSame('Another series', $sermon->series);
        $this->assertSame($provenance, $sermon->title_provenance?->value);
        $this->assertSame($replaceable, $sermon->titleMayBeReplacedByAnalysis());
    }

    #[Test]
    public function it_updates_basic_sermon_fields(): void
    {
        $sermon = Sermon::factory()->create([
            'title' => 'Old Title',
            'slug' => 'old-slug',
            'date' => '2025-01-01',
            'service' => SermonService::Morning,
            'duration' => 1800,
        ]);

        $data = $this->validData([
            'title' => 'New Title',
            'slug' => 'new-slug',
            'date' => '2025-02-01',
            'service' => SermonService::Evening->value,
            'duration' => 2000,
        ]);

        $this->action->execute($sermon, $data);

        $sermon->refresh();
        $this->assertEquals('New Title', $sermon->title);
        $this->assertEquals('new-slug', $sermon->slug);
        $this->assertEquals('2025-02-01', $sermon->date->format('Y-m-d'));
        $this->assertEquals(SermonService::Evening, $sermon->service);
        $this->assertEquals(2000, $sermon->duration);
    }

    #[Test]
    public function it_resolves_preacher_by_id(): void
    {
        $sermon = Sermon::factory()->create(['preacher' => 'Old Preacher', 'preacher_id' => null]);
        $preacher = Preacher::factory()->create(['name' => 'Dr. Martyn Lloyd-Jones']);

        $data = $this->validData([
            'preacherId' => $preacher->id,
            'preacher' => 'Ignored Name',
        ]);

        $this->action->execute($sermon, $data);

        $sermon->refresh();
        $this->assertEquals('Dr. Martyn Lloyd-Jones', $sermon->preacher);
        $this->assertEquals($preacher->id, $sermon->preacher_id);
        $this->assertEquals(PreacherSource::Manual, $sermon->preacher_source);
    }

    #[Test]
    public function it_resolves_preacher_by_name_when_id_is_null(): void
    {
        $sermon = Sermon::factory()->create(['preacher' => 'Old Preacher']);

        $resolvedPreacher = Preacher::factory()->create(['name' => 'Charles Spurgeon']);

        // The issue is that the PreacherAliasObserver is firing and it resolves SermonIdentitySyncService
        // from the container. If it's a mock without the specific method expected, it fails.
        // Let's use a real instance for this test to avoid the observer complication,
        // OR mock the observer's dependency.

        $this->mock(PreacherResolutionService::class, function ($mock) use ($resolvedPreacher) {
            $mock->shouldReceive('resolve')->with('Charles Spurgeon')->once()->andReturn($resolvedPreacher);
        });

        $this->action = app(SaveSermonDetails::class);

        $data = $this->validData([
            'preacherId' => null,
            'preacher' => 'Charles Spurgeon',
        ]);

        $this->action->execute($sermon, $data);

        $sermon->refresh();
        $this->assertEquals('Charles Spurgeon', $sermon->preacher);
        $this->assertEquals($resolvedPreacher->id, $sermon->preacher_id);
    }

    #[Test]
    public function it_associates_existing_scripture_passage(): void
    {
        $sermon = Sermon::factory()->create(['reference' => 'Old Ref', 'scripture_passage_id' => null]);
        $passage = ScripturePassage::factory()->create(['normalized_reference' => 'John 3:16']);

        $mockSync = $this->mock(SermonIdentitySyncService::class);
        $mockSync->shouldReceive('findExistingScripturePassage')->with('John 3:16')->andReturn($passage);
        $mockSync->shouldReceive('syncForPersistence')->byDefault();
        $mockSync->shouldReceive('backfillSermonsForAlias')->byDefault();

        $this->action = app(SaveSermonDetails::class);

        $data = $this->validData(['reference' => 'John 3:16']);

        $this->action->execute($sermon, $data);

        $sermon->refresh();
        $this->assertEquals('John 3:16', $sermon->reference);
        $this->assertEquals($passage->id, $sermon->scripture_passage_id);
    }

    #[Test]
    public function it_triggers_scripture_enrichment_when_reference_changes(): void
    {
        $sermon = Sermon::factory()->create(['reference' => 'John 3:16']);

        $this->mock(QueueScriptureEnrichment::class, function ($mock) {
            $mock->shouldReceive('dispatch')->once();
        });

        $this->action = app(SaveSermonDetails::class);

        $data = $this->validData(['reference' => 'Romans 8:28']);

        $this->action->execute($sermon, $data);
    }

    #[Test]
    public function it_withdraws_the_contradiction_hold_when_the_reference_is_corrected(): void
    {
        $sermon = Sermon::factory()->create(['reference' => 'Matthew 2:1-12']);
        $run = MediaProcessingLog::factory()->livestream()->completed()->create(['sermon_id' => $sermon->id]);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => null,
            'section_type' => ServiceSectionType::Sermon,
            'start_time' => 600,
            'end_time' => 2400,
            'duration' => 1800,
            'needs_manual_review' => true,
            'metadata' => ['sermon_reference' => '2 Corinthians 9:15', 'review_flags' => [FlagPublishedReferenceContradictsSermon::FLAG]],
        ]);

        $this->action->execute($sermon, $this->validData(['reference' => '2 Corinthians 9:15']));

        $section->refresh();
        $this->assertNotContains(FlagPublishedReferenceContradictsSermon::FLAG, $section->metadata?->toArray()['review_flags'] ?? []);
        $this->assertFalse($section->needs_manual_review);
    }

    #[Test]
    public function it_withdraws_the_contradiction_hold_when_the_reference_is_cleared(): void
    {
        $sermon = Sermon::factory()->create(['reference' => 'Matthew 2:1-12']);
        $run = MediaProcessingLog::factory()->livestream()->completed()->create(['sermon_id' => $sermon->id]);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => null,
            'section_type' => ServiceSectionType::Sermon,
            'start_time' => 600,
            'end_time' => 2400,
            'duration' => 1800,
            'needs_manual_review' => true,
            'metadata' => ['sermon_reference' => '2 Corinthians 9:15', 'review_flags' => [FlagPublishedReferenceContradictsSermon::FLAG]],
        ]);

        $this->action->execute($sermon, $this->validData(['reference' => '']));

        $section->refresh();
        $this->assertNotContains(FlagPublishedReferenceContradictsSermon::FLAG, $section->metadata?->toArray()['review_flags'] ?? []);
        $this->assertFalse($section->needs_manual_review);
    }

    #[Test]
    public function it_does_not_trigger_enrichment_when_reference_is_unchanged(): void
    {
        $sermon = Sermon::factory()->create(['reference' => 'John 3:16']);

        $this->mock(QueueScriptureEnrichment::class, function ($mock) {
            $mock->shouldReceive('dispatch')->never();
        });

        $this->action = app(SaveSermonDetails::class);

        $data = $this->validData(['reference' => 'John 3:16']);

        $this->action->execute($sermon, $data);
    }

    #[Test]
    public function it_filters_empty_sermon_points(): void
    {
        $sermon = Sermon::factory()->create();

        $data = $this->validData([
            'points' => ['Point 1', '', 'Point 2', null, '  '],
        ]);

        $this->action->execute($sermon, $data);

        $sermon->refresh();
        $this->assertEquals(['Point 1', 'Point 2', '  '], array_values($sermon->points));
    }

    #[Test]
    public function it_clears_needs_preacher_review_flag(): void
    {
        $sermon = Sermon::factory()->create(['needs_preacher_review' => true]);

        $data = $this->validData();

        $this->action->execute($sermon, $data);

        $sermon->refresh();
        $this->assertFalse($sermon->needs_preacher_review);
    }

    #[Test]
    public function it_falls_back_to_manual_preacher_name_when_id_is_invalid(): void
    {
        $sermon = Sermon::factory()->create(['preacher' => 'Old Preacher']);

        $data = $this->validData([
            'preacherId' => 99999,
            'preacher' => 'Manual Name',
            'preacherSource' => PreacherSource::Id3->value,
        ]);

        $this->action->execute($sermon, $data);

        $sermon->refresh();
        $this->assertEquals('Manual Name', $sermon->preacher);
        $this->assertNull($sermon->preacher_id);
        $this->assertEquals(PreacherSource::Id3, $sermon->preacher_source);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{
     *   title: string, slug: string, date: string, service: string,
     *   preacher: string, preacherId: ?int, preacherSource: ?string,
     *   preacherConfidence: ?float, duration: ?float,
     *   segmentStartTime: ?float, segmentEndTime: ?float,
     *   downloadCount: ?int, reference: ?string, series: ?string,
     *   summary: ?string, points: array<int,string>,
     *   showSummary: bool, showPoints: bool, partialRecording: bool
     * }
     */
    private function validData(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Test Sermon',
            'slug' => 'test-sermon',
            'date' => '2025-01-01',
            'service' => SermonService::Morning->value,
            'preacher' => 'John Doe',
            'preacherId' => null,
            'preacherSource' => PreacherSource::Manual->value,
            'preacherConfidence' => 1.0,
            'duration' => 1800.0,
            'segmentStartTime' => 0.0,
            'segmentEndTime' => 1800.0,
            'downloadCount' => 0,
            'reference' => 'John 1:1',
            'series' => 'Test Series',
            'summary' => 'Test Summary',
            'points' => ['Point 1'],
            'showSummary' => true,
            'showPoints' => true,
            'partialRecording' => false,
        ], $overrides);
    }
}
