<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Data\ChurchServiceSourceRevision;
use App\Enums\ChurchServiceCanonicalFinalization;
use App\Enums\ChurchServiceEvidenceKind;
use App\Enums\ChurchServiceOccurrenceState;
use App\Enums\ChurchServiceProposalStatus;
use App\Enums\ChurchServiceSource;
use App\Models\ChurchService;
use App\Models\ChurchServiceItemAssertion;
use App\Models\ChurchServiceSourceRecord;
use App\Models\LivestreamSegment;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Services\ChurchService\ChurchServiceAssertionNormalizer;
use App\Services\ChurchService\ChurchServiceProjector;
use App\Services\ChurchService\ChurchServiceSourceRevisionLineageInspector;
use App\Services\Scripture\ScriptureReferenceResolver;
use App\Support\CanonicalJson;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ChurchServiceProjectorTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function every_machine_source_arrival_order_produces_the_same_projection(): void
    {
        $manifests = [];

        foreach ($this->sourcePermutations() as $index => $sources) {
            $service = ChurchService::factory()->create(['date' => '2026-09-0'.($index + 1)]);

            foreach ($sources as $source) {
                $this->ingest($service, $source);
            }

            $service->refresh();
            $manifests[] = CanonicalJson::encode([
                'hash' => $service->canonical_hash,
                'source_summary' => $service->source_summary,
                'summary' => $service->summary,
                'notices' => $service->notices,
                'chapter_markers' => $service->chapter_markers,
                'items' => $service->items()
                    ->orderBy('position')
                    ->get([
                        'position',
                        'canonical_identity',
                        'type',
                        'title',
                        'source_title',
                        'occurrence_state',
                    ])
                    ->toArray(),
            ]);
        }

        $this->assertCount(1, array_unique($manifests), implode("\n", array_unique($manifests)));
    }

    #[Test]
    public function it_derives_occurrence_states_and_field_authority_from_all_active_evidence(): void
    {
        $service = ChurchService::factory()->create();

        $this->ingest($service, ChurchServiceSource::Livestream);
        $this->ingest($service, ChurchServiceSource::Email);
        $this->ingest($service, ChurchServiceSource::OpenLp);

        $items = $service->items()->get()->keyBy('canonical_identity');

        $this->assertSame(
            ChurchServiceOccurrenceState::PlannedAndObserved,
            $items['song:opening-song#1']->occurrence_state,
        );
        $this->assertSame('OpenLP song title', $items['song:opening-song#1']->title);
        $this->assertSame(
            ChurchServiceOccurrenceState::ObservedOnly,
            $items['custom:welcome#1']->occurrence_state,
        );
        $this->assertSame(
            ChurchServiceOccurrenceState::PlannedOnly,
            $items['bibles:john 3:16#1']->occurrence_state,
        );
        // A part of the service the recording witnessed takes the recording's title (policy 10, decided 2026-12-18).
        $this->assertSame('Observed sermon title', $items['custom:sermon#1']->title);
        $this->assertSame('mixed', $service->fresh()->source_summary);
        $this->assertSame(
            [ChurchServiceSource::Email->value, ChurchServiceSource::Livestream->value, ChurchServiceSource::OpenLp->value],
            collect($items['song:opening-song#1']->provenanceSources())->map->value->sort()->values()->all(),
        );
    }

    #[Test]
    public function planned_only_items_are_inserted_between_observed_plan_anchors(): void
    {
        $service = ChurchService::factory()->create();

        $this->ingestItems($service, ChurchServiceSource::Email, [
            $this->item(1, 'custom', 'Welcome', 'welcome'),
            $this->item(2, 'custom', 'Prayer', 'prayer'),
            $this->item(3, 'custom', 'Sermon', 'sermon'),
        ]);
        $this->ingestItems($service, ChurchServiceSource::Livestream, [
            [...$this->item(1, 'custom', 'Welcome', 'welcome'), 'start_seconds' => 10.0],
            [...$this->item(2, 'custom', 'Sermon', 'sermon'), 'start_seconds' => 50.0],
        ], ChurchServiceEvidenceKind::Observed);

        $this->assertSame(
            ['Welcome', 'Prayer', 'Sermon'],
            $service->fresh()->items()->orderBy('position')->pluck('title')->all(),
        );
    }

    #[Test]
    public function joining_a_reading_lets_the_recording_settle_conflicting_plan_order(): void
    {
        $service = ChurchService::factory()->create();
        $reference = 'Genesis 8:13-22, 9:1-17';
        $reading = [...$this->item(2, 'bibles', $reference, $reference), 'section_type' => 'bible_reading', 'scripture_reference' => $reference];
        $song = $this->item(1, 'songs', 'Harvest', 'harvest');
        $this->ingestItems($service, ChurchServiceSource::OpenLp, [$song, $reading]);
        $this->ingestItems($service, ChurchServiceSource::Livestream, [
            [...$reading, 'position' => 1], [...$song, 'position' => 2],
        ], ChurchServiceEvidenceKind::Observed);
        $this->ingestItems($service, ChurchServiceSource::Email, [
            [...$this->item(1, 'bibles', 'Bible Reading Phil Genesis 8:13 - 9:17', 'reading'), 'section_type' => 'bible_reading'],
            [...$song, 'position' => 2],
        ]);

        $projection = app(ChurchServiceProjector::class)->project($this->loadedRecords($service));
        $this->assertCount(2, $projection->items);
        $this->assertNotContains('order_inversion', array_column($projection->conflicts, 'kind'));
        $this->assertSame([$reference, 'Harvest'], array_column($projection->items, 'title'));
    }

    /**
     * Two plans disagreeing about order is settled by the recording when it places both items: the
     * projection already shows the recorded order, so the question asked for nothing it would use.
     */
    #[Test]
    #[DataProvider('recordedOrders')]
    public function a_recording_that_places_both_items_settles_a_plan_inversion(string $grade, bool $missing, bool $contradictoryTimes, bool $settles): void
    {
        $service = ChurchService::factory()->create();
        $first = $this->item(1, 'songs', 'Grace', 'grace');
        $second = $this->item(2, 'songs', 'Glory', 'glory');
        $this->ingestItems($service, ChurchServiceSource::Email, [$first, $second]);
        $this->ingestItems($service, ChurchServiceSource::OpenLp, [[...$second, 'position' => 1], [...$first, 'position' => 2]]);
        $heard = [[...$second, 'position' => 1, 'start_seconds' => 30.0]];
        if (! $missing) {
            $heard[] = [...$first, 'position' => 2, 'start_seconds' => $contradictoryTimes ? 10.0 : 60.0];
        }
        $this->ingestItems($service, ChurchServiceSource::Livestream, $heard, ChurchServiceEvidenceKind::Observed, [
            'historic_import' => true, 'corroboration_grade' => $grade,
        ]);

        $projection = app(ChurchServiceProjector::class)->project($this->loadedRecords($service));
        $conflict = collect($projection->conflicts)->firstWhere('kind', 'order_inversion');
        if ($settles) {
            $this->assertNull($conflict);
        } else {
            $this->assertNotNull($conflict);
            $this->assertStringNotContainsString('The recording', $conflict['reason']);
        }
    }

    /** @return array<string, array{string, bool, bool, bool}> */
    public static function recordedOrders(): array
    {
        return [
            'complete' => ['full', false, false, true],
            'short recording' => ['short_partial', false, false, false],
            'missing one song' => ['full', true, false, false],
            'timing contradicts section order' => ['full', false, true, false],
        ];
    }

    #[Test]
    public function an_inversion_the_recording_does_not_place_keeps_the_question(): void
    {
        $service = ChurchService::factory()->create();
        $grace = $this->item(1, 'songs', 'Grace', 'grace');
        $glory = $this->item(2, 'songs', 'Glory', 'glory');
        $bread = $this->item(3, 'songs', 'Bread', 'bread');
        $wine = $this->item(4, 'songs', 'Wine', 'wine');
        $this->ingestItems($service, ChurchServiceSource::Email, [$grace, $glory, $bread, $wine]);
        $this->ingestItems($service, ChurchServiceSource::OpenLp, [
            [...$glory, 'position' => 1], [...$grace, 'position' => 2], [...$wine, 'position' => 3], [...$bread, 'position' => 4],
        ]);
        $this->ingestItems($service, ChurchServiceSource::Livestream, [
            [...$glory, 'position' => 1], [...$grace, 'position' => 2], [...$bread, 'position' => 3],
        ], ChurchServiceEvidenceKind::Observed);

        $projection = app(ChurchServiceProjector::class)->project($this->loadedRecords($service));
        $conflict = collect($projection->conflicts)->firstWhere('kind', 'order_inversion');
        $this->assertNotNull($conflict);
        $this->assertStringContainsString('The recording follows OpenLP for this pair.', $conflict['reason']);
    }

    #[Test]
    public function only_an_unclaimed_slide_heading_immediately_before_a_confirmed_passage_is_a_label(): void
    {
        $service = ChurchService::factory()->create();
        $heading = [...$this->item(1, 'bibles', 'Bible Reading', 'heading'), 'section_type' => 'bible_reading'];
        $reading = [...$this->item(2, 'bibles', 'Joshua 3:1-17', 'joshua'), 'section_type' => 'bible_reading', 'scripture_reference' => 'Joshua 3:1-17'];
        $this->ingestItems($service, ChurchServiceSource::OpenLp, [$heading, $reading]);
        $project = fn () => app(ChurchServiceProjector::class)->project($this->loadedRecords($service));
        $this->assertCount(2, $project()->items);

        $this->ingestItems($service, ChurchServiceSource::Email, [$reading]);
        $projection = $project();
        $this->assertSame(['Joshua 3:1-17'], array_column($projection->items, 'title'));
        $this->assertSame('joshua', $projection->items[0]['openlp_search_title']);
        $this->assertTrue(app(ChurchServiceProjector::class)->hasCompleteAudit($this->loadedRecords($service), $projection));
        $this->assertCount(3, $projection->items[0]['metadata']['source_assertion_hashes']);
        $this->assertCount(3, $projection->fieldDecisions);
        $this->assertSame([], $projection->conflicts);

        $other = ChurchService::factory()->create();
        $this->ingestItems($other, ChurchServiceSource::OpenLp, [$heading, $this->item(2, 'songs', 'Grace', 'grace'), [...$reading, 'position' => 3]]);
        $this->ingestItems($other, ChurchServiceSource::Email, [$reading]);
        $this->assertCount(3, app(ChurchServiceProjector::class)->project($this->loadedRecords($other))->items);
    }

    #[Test]
    public function a_chapter_label_joins_the_split_reading_but_preserves_the_order_dispute(): void
    {
        $service = ChurchService::factory()->create();
        $reference = 'Joshua 4:1-24, 5:1';
        $song = $this->item(1, 'songs', 'Harvest', 'harvest');
        $this->ingestItems($service, ChurchServiceSource::OpenLp, [
            $song,
            [...$this->item(2, 'bibles', $reference, $reference), 'section_type' => 'bible_reading', 'scripture_reference' => $reference],
        ]);
        $this->ingestItems($service, ChurchServiceSource::Email, [
            [...$this->item(1, 'bibles', 'Bible Reading: Joshua Ch.4:1-5:1', 'reading'), 'section_type' => 'bible_reading'],
            [...$song, 'position' => 2],
        ]);

        $projection = app(ChurchServiceProjector::class)->project($this->loadedRecords($service));
        $this->assertCount(2, $projection->items);
        $this->assertContains($reference, array_column($projection->items, 'title'));
        $this->assertContains('order_inversion', array_column($projection->conflicts, 'kind'));
    }

    #[Test]
    #[DataProvider('plannedReadings')]
    public function only_unique_equivalent_plan_readings_join(string $email, string $slides, bool $repeat, bool $joins): void
    {
        $service = ChurchService::factory()->create();
        $reading = [...$this->item(1, 'bibles', $slides, $slides), 'section_type' => 'bible_reading', 'scripture_reference' => $slides];
        $plan = [$reading];
        if ($repeat) {
            $plan[] = [...$reading, 'position' => 2, 'canonical_identity' => 'repeat'];
        }
        $this->ingestItems($service, ChurchServiceSource::OpenLp, $plan);
        $this->ingestItems($service, ChurchServiceSource::Email, [
            [...$this->item(1, 'bibles', $email, $email), 'section_type' => 'bible_reading', 'scripture_reference' => $email],
        ]);

        $items = app(ChurchServiceProjector::class)->project($this->loadedRecords($service))->items;
        $this->assertCount(count($plan) + ($joins ? 0 : 1), $items);
        if ($joins) {
            $this->assertSame($slides, $items[0]['title']);
            $this->assertEqualsCanonicalizing(['openlp', 'email'], $items[0]['metadata']['source_assertion_sources']);

            $this->ingestItems($service, ChurchServiceSource::Livestream, [$reading], ChurchServiceEvidenceKind::Observed);
            $recorded = app(ChurchServiceProjector::class)->project($this->loadedRecords($service))->items;
            $this->assertCount(1, $recorded);
            $this->assertSame(ChurchServiceOccurrenceState::PlannedAndObserved->value, $recorded[0]['occurrence_state']);
            $this->assertCount(3, $recorded[0]['metadata']['source_assertion_sources']);
        }
    }

    /** @return array<string, array{string, string, bool, bool}> */
    public static function plannedReadings(): array
    {
        return [
            'whole psalm' => ['Psalm 18', 'Psalms 18:1-50', false, true],
            'split on slides' => ['Colossians 2:20-3:17', 'Colossians 2:20-23, 3:1-17', false, true],
            'split in email' => ['Joshua 4:1-24, 5:1', 'Joshua 4:1-5:1', false, true],
            'subset' => ['Psalm 18', 'Psalms 18:1-49', false, false],
            'gap' => ['Joshua 4:1-23, 5:1', 'Joshua 4:1-5:1', false, false],
            'repeated' => ['Psalm 18', 'Psalms 18:1-50', true, false],
        ];
    }

    #[Test]
    #[DataProvider('slideReadings')]
    public function an_email_label_must_cover_the_exact_reading_already_on_slides_and_recording(string $label, string $reference, bool $joins): void
    {
        $service = ChurchService::factory()->create();
        $reading = [...$this->item(1, 'bibles', $reference, $reference), 'section_type' => 'bible_reading', 'scripture_reference' => $reference];
        $this->ingestItems($service, ChurchServiceSource::OpenLp, [$reading]);
        $this->ingestItems($service, ChurchServiceSource::Livestream, [$reading], ChurchServiceEvidenceKind::Observed);
        $this->ingestItems($service, ChurchServiceSource::Email, [
            [...$this->item(1, 'bibles', $label, $label), 'section_type' => 'bible_reading'],
        ]);

        $items = app(ChurchServiceProjector::class)->project($this->loadedRecords($service))->items;
        $this->assertCount($joins ? 1 : 2, $items);
        if ($joins) {
            $this->assertSame($reference, $items[0]['title']);
            $this->assertSame(ChurchServiceOccurrenceState::PlannedAndObserved->value, $items[0]['occurrence_state']);
            $this->assertCount(3, $items[0]['metadata']['source_assertion_sources']);
        }
    }

    /** @return array<string, array{string, string, bool}> */
    public static function slideReadings(): array
    {
        $label = 'Bible Reading Phil Genesis 8:13 - 9:17';

        return [
            'chapter boundary' => [$label, 'Genesis 8:13-22, 9:1-17', true],
            'repeated verse' => [$label, 'Genesis 8:13-22, 8:22-9:17', false],
            'instruction before passage' => ['Bible Reading Not Genesis 8:13-22', 'Genesis 8:13-22', false],
            'instruction after passage' => ['Reading: Genesis 8:13-22 – Cancelled', 'Genesis 8:13-22', false],
            'missing verse' => [$label, 'Genesis 8:13-21, 9:1-17', false],
            'short reading' => ['Reading: Genesis 8:13-17', 'Genesis 8:13-22', false],
            'reader after passage' => ['Reading: Luke 1:26-38 – Jack W', 'Luke 1:26-38', true],
            'uncertain' => ['Reading: Luke 1:26-38 ??', 'Luke 1:26-38', false],
        ];
    }

    #[Test]
    public function a_labelled_email_reading_joins_the_recorded_passage_without_displaying_reader_notes(): void
    {
        $service = ChurchService::factory()->create();
        $line = 'Bible Reading: Luke 24:1-12 (Joanne to read at church)';
        $this->ingestItems($service, ChurchServiceSource::Email, [
            [...$this->item(1, 'bibles', $line, $line), 'section_type' => 'bible_reading'],
        ]);
        $this->ingestItems($service, ChurchServiceSource::Livestream, [
            [...$this->item(1, 'bibles', 'Bible reading', 'luke 24'), 'section_type' => 'bible_reading', 'scripture_reference' => 'Luke 24:1-12'],
        ], ChurchServiceEvidenceKind::Observed);

        $items = app(ChurchServiceProjector::class)->project($this->loadedRecords($service))->items;
        $this->assertSame(['Luke 24:1-12'], array_column($items, 'title'));
        $this->assertSame($line, $items[0]['source_title']);
        $this->assertSame(ChurchServiceOccurrenceState::PlannedAndObserved->value, $items[0]['occurrence_state']);
    }

    #[Test]
    #[DataProvider('readingLabels')]
    public function reading_labels_require_one_unambiguous_passage(string $label, bool $repeat, bool $joins): void
    {
        $service = ChurchService::factory()->create();
        $this->ingestItems($service, ChurchServiceSource::Email, [
            [...$this->item(1, 'bibles', $label, $label), 'section_type' => 'bible_reading'],
        ]);
        $reading = [...$this->item(1, 'bibles', 'Old Testament', 'genesis 48'), 'section_type' => 'bible_reading', 'scripture_reference' => 'Genesis 48'];
        $heard = [$reading];
        if ($repeat) {
            $heard[] = [...$reading, 'position' => 2, 'title' => 'Second reading', 'canonical_identity' => 'repeat'];
        }
        $this->ingestItems($service, ChurchServiceSource::Livestream, $heard, ChurchServiceEvidenceKind::Observed);

        $items = app(ChurchServiceProjector::class)->project($this->loadedRecords($service))->items;
        $this->assertCount(count($heard) + ($joins ? 0 : 1), $items);
        $this->assertContains($joins ? 'Genesis 48:1-22' : $label, array_column($items, 'title'));
    }

    /** @return array<string, array{string, bool, bool}> */
    public static function readingLabels(): array
    {
        return [
            'chapter around the planned passage' => ['Bible reading: Genesis 48:1-22 (reader tbc)', false, true],
            'repeated chapter' => ['Reading: Genesis 48:1-22', true, false],
            'different chapter' => ['Reading: Genesis 49:1-22', false, false],
            'generic label' => ['Bible reading', false, false],
            'second reference' => ['Bible reading: Genesis 48 (or 49)', false, false],
            'uncertain' => ['Bible reading: Genesis 48 ??', false, false],
        ];
    }

    #[Test]
    public function email_lines_stay_between_their_own_shared_songs_even_when_slides_omit_them(): void
    {
        $service = ChurchService::factory()->create();
        $this->ingestItems($service, ChurchServiceSource::OpenLp, [
            $this->item(1, 'songs', 'First', 'first'),
            $this->item(2, 'songs', 'Last', 'last'),
        ]);
        $this->ingestItems($service, ChurchServiceSource::Email, [
            $this->item(1, 'custom', 'Welcome', 'welcome'),
            $this->item(2, 'songs', 'First', 'first'),
            $this->item(3, 'custom', 'Prayer', 'prayer'),
            $this->item(4, 'custom', 'Talk', 'talk'),
            $this->item(5, 'songs', 'Last', 'last'),
            $this->item(6, 'custom', 'Blessing', 'blessing'),
        ]);

        $projector = app(ChurchServiceProjector::class);
        $this->assertSame(
            ['Welcome', 'First', 'Prayer', 'Talk', 'Last', 'Blessing'],
            array_column($projector->project($this->loadedRecords($service))->items, 'title'),
        );

        $this->ingestItems($service, ChurchServiceSource::Livestream, [
            $this->item(1, 'songs', 'First', 'first'),
            $this->item(2, 'songs', 'Last', 'last'),
            $this->item(3, 'songs', 'Encore', 'encore'),
        ], ChurchServiceEvidenceKind::Observed);
        $this->assertSame(
            ['Welcome', 'First', 'Prayer', 'Talk', 'Last', 'Blessing', 'Encore'],
            array_column($projector->project($this->loadedRecords($service))->items, 'title'),
        );
    }

    #[Test]
    public function crossed_email_anchors_leave_the_slide_order_and_existing_gap_alone(): void
    {
        $service = ChurchService::factory()->create();
        $this->ingestItems($service, ChurchServiceSource::OpenLp, [
            $this->item(1, 'songs', 'First', 'first'),
            $this->item(2, 'songs', 'Last', 'last'),
        ]);
        $this->ingestItems($service, ChurchServiceSource::Email, [
            $this->item(1, 'songs', 'Last', 'last'),
            $this->item(2, 'custom', 'Prayer', 'prayer'),
            $this->item(3, 'songs', 'First', 'first'),
        ]);

        $items = app(ChurchServiceProjector::class)->project($this->loadedRecords($service))->items;
        $this->assertSame(['First', 'Last', 'Prayer'], array_column($items, 'title'));
    }

    /**
     * Service 529 (2026-12-10 rehearsal): the run's sections carry positions but no timings. Items
     * the plan did not have must keep their place in the recording, not fall to the end.
     */
    #[Test]
    public function untimed_observed_items_the_plan_lacks_keep_their_place_in_the_recording(): void
    {
        $service = ChurchService::factory()->create();

        $this->ingestItems($service, ChurchServiceSource::OpenLp, [
            $this->item(1, 'images', 'Notices', 'notices'),
            $this->item(2, 'songs', 'O God Beyond All Praising', 'o god beyond all praising'),
        ]);
        $this->ingestItems($service, ChurchServiceSource::Livestream, [
            $this->item(1, 'custom', 'Welcome', 'welcome'),
            $this->item(2, 'images', 'Notices', 'notices'),
            $this->item(3, 'custom', 'Opening prayer', 'opening prayer'),
            $this->item(4, 'songs', 'O God Beyond All Praising', 'o god beyond all praising'),
        ], ChurchServiceEvidenceKind::Observed);

        $this->assertSame(
            ['Welcome', 'Notices', 'Opening prayer', 'O God Beyond All Praising'],
            $service->fresh()->items()->orderBy('position')->pluck('title')->all(),
        );
    }

    #[Test]
    public function untimed_livestream_items_follow_the_recording_section_order(): void
    {
        $service = ChurchService::factory()->create();

        $this->ingestItems($service, ChurchServiceSource::Livestream, [
            [
                ...$this->item(1, 'bibles', 'Ephesians 2', 'ephesians 2'),
                'section_type' => 'bible_reading',
                'scripture_reference' => 'Ephesians 2',
            ],
            [
                ...$this->item(2, 'custom', 'But God: Divine Reversals', 'but god divine reversals'),
                'section_type' => 'sermon',
            ],
        ], ChurchServiceEvidenceKind::Observed);

        $this->assertSame(
            ['Ephesians 2', 'But God: Divine Reversals'],
            $service->items()->orderBy('position')->pluck('title')->all(),
        );
    }

    #[Test]
    public function compatible_incomplete_sources_match_without_a_proposal(): void
    {
        $service = ChurchService::factory()->create();

        $this->ingestItems($service, ChurchServiceSource::Email, [[
            ...$this->item(1, 'songs', 'Come Thou Fount', 'come thou fount'),
            'song_canonical_key' => null,
        ]]);
        $this->ingestItems($service, ChurchServiceSource::OpenLp, [[
            ...$this->item(1, 'songs', 'Come Thou Fount of Every Blessing', 'come thou fount'),
            'song_canonical_key' => 'come-thou-fount',
        ]]);

        $service = $service->fresh();

        $this->assertCount(1, $service->items);
        $this->assertSame('song:come-thou-fount#1', $service->items->sole()->canonical_identity);
        $this->assertSame([], $service->mergeProposals()->get()->all());
    }

    #[Test]
    public function an_evidence_tier_email_finalises_after_openlp_corroborates_planned_song_membership_count_and_order(): void
    {
        $service = ChurchService::factory()->create();
        $emailFingerprint = [
            'format' => 'email-plan',
            'version' => 2,
            'unattended_content_finalization' => false,
        ];
        $items = [
            $this->item(1, 'songs', 'Come Thou Fount', 'come-thou-fount'),
            $this->item(2, 'songs', 'Be Thou My Vision', 'be-thou-my-vision'),
        ];

        $this->ingestItems($service, ChurchServiceSource::Email, $items, processingFingerprint: $emailFingerprint);

        $service->refresh();
        $this->assertNull($service->canonical_finalization);
        $this->assertTrue($service->needs_review);
        $this->assertSame('projection_requires_review', $service->review_reason);
        $this->assertContains(
            'uncorroborated_content_dimension',
            array_column($service->mergeProposals()->latest('id')->firstOrFail()->conflicts, 'kind'),
        );

        $this->ingestItems($service, ChurchServiceSource::OpenLp, $items);

        $service->refresh();
        $this->assertSame(ChurchServiceCanonicalFinalization::Automatic, $service->canonical_finalization);
        $this->assertFalse($service->needs_review);
        $this->assertNull($service->review_reason);
        $this->assertSame([], $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->get()->all());
    }

    /**
     * Settling the last proposal withdraws the projection's own reason, not the service's other
     * questions. A flagged section of the service's run still needs a person, so the service stays
     * flagged (service review backlog plan, slice 3, 2026-12-10).
     */
    #[Test]
    public function a_projection_that_settles_the_last_proposal_keeps_a_service_flagged_for_its_flagged_section(): void
    {
        $service = ChurchService::factory()->create();
        $emailFingerprint = [
            'format' => 'email-plan',
            'version' => 2,
            'unattended_content_finalization' => false,
        ];
        $items = [
            $this->item(1, 'songs', 'Come Thou Fount', 'come-thou-fount'),
            $this->item(2, 'songs', 'Be Thou My Vision', 'be-thou-my-vision'),
        ];
        $run = MediaProcessingLog::factory()->create(['church_service_id' => $service->id]);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'needs_manual_review' => true,
        ]);

        $this->ingestItems($service, ChurchServiceSource::Email, $items, processingFingerprint: $emailFingerprint);
        $this->assertSame('projection_requires_review', $service->refresh()->review_reason);

        $this->ingestItems($service, ChurchServiceSource::OpenLp, $items);

        $service->refresh();
        $this->assertSame(ChurchServiceCanonicalFinalization::Automatic, $service->canonical_finalization);
        $this->assertNull($service->review_reason);
        $this->assertSame([], $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->get()->all());
        $this->assertTrue($service->needs_review);
    }

    /**
     * Livestream was restricted to `song_order` alone, with no rationale recorded in
     * the plan or the code. The restriction cannot hold: all three dimensions are
     * views of one list, so proving the sequence proves the set and its size. The
     * maintainer ruled on 2026-08-24 that a livestream corroborates all three — it is
     * the record of what was actually sung, where OpenLP is only the plan.
     */
    #[Test]
    public function an_evidence_tier_email_finalises_after_a_livestream_corroborates_all_three_song_dimensions(): void
    {
        $service = ChurchService::factory()->create();
        $items = [
            $this->item(1, 'songs', 'Come Thou Fount', 'come-thou-fount'),
            $this->item(2, 'songs', 'Be Thou My Vision', 'be-thou-my-vision'),
        ];

        $this->ingestItems($service, ChurchServiceSource::Email, $items, processingFingerprint: [
            'format' => 'email-plan',
            'version' => 2,
            'unattended_content_finalization' => false,
        ]);

        $service->refresh();
        $this->assertNull($service->canonical_finalization);
        $this->assertContains(
            'uncorroborated_content_dimension',
            array_column($service->mergeProposals()->latest('id')->firstOrFail()->conflicts, 'kind'),
        );

        $conflicts = $service->mergeProposals()->latest('id')->firstOrFail()->conflicts;
        $this->assertStringContainsString('No OpenLP plan or recording', collect($conflicts)->firstWhere('kind', 'uncorroborated_content_dimension')['reason']);

        $this->ingestItems($service, ChurchServiceSource::Livestream, $items);

        $service->refresh();
        $this->assertSame(ChurchServiceCanonicalFinalization::Automatic, $service->canonical_finalization);
        $this->assertFalse($service->needs_review);
        $this->assertSame([], $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->get()->all());
    }

    /**
     * §0.1 slice 3: a historic recording graded `full` corroborates exactly as a weekly one does.
     *
     * The 2026-08-24 ruling is about a recording of the whole service. A `full` grade is the
     * manifest's approved statement that this recording is one, so nothing about it should differ.
     */
    #[Test]
    public function a_full_historic_livestream_corroborates_all_three_song_dimensions(): void
    {
        $service = ChurchService::factory()->create();
        $items = [
            $this->item(1, 'songs', 'Come Thou Fount', 'come-thou-fount'),
            $this->item(2, 'songs', 'Be Thou My Vision', 'be-thou-my-vision'),
        ];

        $this->ingestItems($service, ChurchServiceSource::Email, $items, processingFingerprint: [
            'format' => 'email-plan',
            'version' => 2,
            'unattended_content_finalization' => false,
        ]);

        $this->ingestItems($service, ChurchServiceSource::Livestream, $items, processingFingerprint: [
            'format' => 'livestream-projection',
            'version' => 1,
            'historic_import' => true,
            'corroboration_grade' => 'full',
        ]);

        $service->refresh();
        $this->assertSame(ChurchServiceCanonicalFinalization::Automatic, $service->canonical_finalization);
        $this->assertFalse($service->needs_review);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function wholeRecordings(): array
    {
        return [
            'weekly' => [[]],
            'historic' => [['historic_import' => true, 'corroboration_grade' => 'full']],
        ];
    }

    /** @param  array<string, mixed>  $lane */
    #[Test]
    #[DataProvider('wholeRecordings')]
    public function a_whole_recording_with_an_unobservable_transcript_window_is_neutral(array $lane): void
    {
        $service = ChurchService::factory()->create();
        $emailItems = [
            $this->item(1, 'songs', 'Come Thou Fount', 'come-thou-fount'),
            $this->item(2, 'songs', 'Be Thou My Vision', 'be-thou-my-vision'),
        ];

        $this->ingestItems($service, ChurchServiceSource::Email, $emailItems, processingFingerprint: [
            'format' => 'email-plan',
            'version' => 2,
            'unattended_content_finalization' => false,
        ]);
        $this->ingestItems($service, ChurchServiceSource::Livestream, [
            $this->item(1, 'custom', 'Sermon', 'sermon'),
        ], processingFingerprint: [
            'format' => 'livestream-projection',
            'version' => 1,
            ...$lane,
            'transcript_unobservable_windows' => [
                ['start' => 0.0, 'end' => 1200.0, 'reason' => 'retranscription_failed'],
            ],
        ]);

        $service->refresh();
        $conflicts = $service->mergeProposals()->latest('id')->firstOrFail()->conflicts;
        $kinds = array_unique(array_column($conflicts, 'kind'));

        $this->assertNotSame(ChurchServiceCanonicalFinalization::Automatic, $service->canonical_finalization);
        $this->assertSame(
            'Cannot verify which songs were planned because of a transcript gap.',
            collect($conflicts)->firstWhere('dimension', 'song_membership')['reason'],
        );
        $this->assertContains('uncorroborated_content_dimension', $kinds);
        $this->assertNotContains('corroboration_mismatch', $kinds);
    }

    /**
     * The safety property this slice exists for: an incomplete historic recording is neutral.
     *
     * Much of 2020 is sermon-only. Such a clip carries no song assertions, so if it were trusted it
     * would "disagree" with a complete Email plan on all three dimensions at once and route a
     * correct service to review — manufacturing a conflict out of a recording that simply was not
     * running yet. HIR-D8 is explicit that source absence is not disagreement, and an incomplete
     * recording is absence of song evidence. It must leave the dimension unfinalised, exactly as if
     * no recording existed.
     *
     * @param  string  $grade  Every non-full grade, and the ungraded case, behave identically.
     */
    #[Test]
    #[DataProvider('nonCorroboratingHistoricGrades')]
    public function a_historic_livestream_that_is_not_full_leaves_song_dimensions_unfinalised(?string $grade): void
    {
        $service = ChurchService::factory()->create();

        $this->ingestItems($service, ChurchServiceSource::Email, [
            $this->item(1, 'songs', 'Come Thou Fount', 'come-thou-fount'),
            $this->item(2, 'songs', 'Be Thou My Vision', 'be-thou-my-vision'),
        ], processingFingerprint: [
            'format' => 'email-plan',
            'version' => 2,
            'unattended_content_finalization' => false,
        ]);

        // A sermon-only clip: it witnessed the service, but not a single song.
        $this->ingestItems($service, ChurchServiceSource::Livestream, [
            $this->item(1, 'custom', 'Sermon', 'sermon'),
        ], processingFingerprint: [
            'format' => 'livestream-projection',
            'version' => 1,
            'historic_import' => true,
            'corroboration_grade' => $grade,
        ]);

        $service->refresh();
        $conflicts = $service->mergeProposals()->latest('id')->firstOrFail()->conflicts;
        $kinds = array_unique(array_column($conflicts, 'kind'));

        $this->assertNotSame(ChurchServiceCanonicalFinalization::Automatic, $service->canonical_finalization);
        $this->assertStringContainsString('recording coverage', collect($conflicts)->firstWhere('kind', 'uncorroborated_content_dimension')['reason']);
        $this->assertContains('uncorroborated_content_dimension', $kinds);
        $this->assertNotContains(
            'corroboration_mismatch',
            $kinds,
            'An incomplete recording must be neutral, never a source of disagreement.',
        );
    }

    /** @return array<string, array{0: string|null}> */
    public static function nonCorroboratingHistoricGrades(): array
    {
        return [
            'sermon-only clip' => ['short_partial'],
            'several files, completeness unadjudicated' => ['fragmented'],
            'duration never established' => ['unknown'],
            'grade never arrived' => [null],
        ];
    }

    /**
     * The qualification is scoped to historic recordings and must not touch weekly processing.
     *
     * An ordinary livestream carries no `historic_import` marker, so it is trusted as before. This
     * is pinned separately because the cheapest wrong implementation — requiring a `full` grade of
     * every livestream — would pass every historic test above and silently stop the weekly path
     * corroborating anything.
     */
    #[Test]
    public function an_ordinary_weekly_livestream_is_unaffected_by_the_historic_grade_rule(): void
    {
        $service = ChurchService::factory()->create();
        $items = [$this->item(1, 'songs', 'Come Thou Fount', 'come-thou-fount')];

        $this->ingestItems($service, ChurchServiceSource::Email, $items, processingFingerprint: [
            'format' => 'email-plan',
            'version' => 2,
            'unattended_content_finalization' => false,
        ]);

        // No historic_import key and no grade: the weekly upload's fingerprint shape.
        $this->ingestItems($service, ChurchServiceSource::Livestream, $items, processingFingerprint: [
            'format' => 'livestream-projection',
            'version' => 1,
            'processing_id' => 'weekly-run',
        ]);

        $service->refresh();
        $this->assertSame(ChurchServiceCanonicalFinalization::Automatic, $service->canonical_finalization);
    }

    /** A livestream that disagrees is a mismatch on every dimension it now proves, not just order. */
    #[Test]
    public function a_livestream_that_disagrees_stages_membership_and_count_alongside_order(): void
    {
        $service = ChurchService::factory()->create();

        $this->ingestItems($service, ChurchServiceSource::Email, [
            $this->item(1, 'songs', 'Come Thou Fount', 'come-thou-fount'),
            $this->item(2, 'songs', 'Be Thou My Vision', 'be-thou-my-vision'),
        ], processingFingerprint: [
            'format' => 'email-plan',
            'version' => 2,
            'unattended_content_finalization' => false,
        ]);

        // The second song was planned but not sung, which only a recording can show.
        $this->ingestItems($service, ChurchServiceSource::Livestream, [
            $this->item(1, 'songs', 'Come Thou Fount', 'come-thou-fount'),
        ]);

        $service->refresh();
        $proposal = $service->mergeProposals()->latest('id')->firstOrFail();
        $dimensions = array_column(
            array_values(array_filter(
                $proposal->conflicts,
                static fn (array $conflict): bool => $conflict['kind'] === 'corroboration_mismatch',
            )),
            'dimension',
        );

        sort($dimensions);
        $this->assertSame(['song_count', 'song_membership', 'song_order'], $dimensions);
    }

    #[Test]
    public function an_email_that_cleared_confidence_and_consensus_remains_automatically_finalisable(): void
    {
        $service = ChurchService::factory()->create();

        $this->ingestItems(
            $service,
            ChurchServiceSource::Email,
            [$this->item(1, 'songs', 'Come Thou Fount', 'come-thou-fount')],
            processingFingerprint: [
                'format' => 'email-plan',
                'version' => 2,
                'unattended_content_finalization' => true,
            ],
        );

        $this->assertSame(ChurchServiceCanonicalFinalization::Automatic, $service->fresh()->canonical_finalization);
        $this->assertFalse($service->fresh()->needs_review);
    }

    #[Test]
    public function an_independent_song_dimension_mismatch_stages_the_email_evidence_for_review(): void
    {
        $service = ChurchService::factory()->create();
        $emailFingerprint = [
            'format' => 'email-plan',
            'version' => 2,
            'unattended_content_finalization' => false,
        ];

        $this->ingestItems($service, ChurchServiceSource::Email, [
            $this->item(1, 'songs', 'Come Thou Fount', 'come-thou-fount'),
            $this->item(2, 'songs', 'Be Thou My Vision', 'be-thou-my-vision'),
        ], processingFingerprint: $emailFingerprint);
        $this->ingestItems($service, ChurchServiceSource::OpenLp, [
            $this->item(1, 'songs', 'Come Thou Fount', 'come-thou-fount'),
        ]);

        $proposal = $service->fresh()->mergeProposals()->latest('id')->firstOrFail();

        $this->assertTrue($service->fresh()->needs_review);
        $this->assertContains('corroboration_mismatch', array_column($proposal->conflicts, 'kind'));
        $this->assertContains(
            'song_count',
            array_column(
                array_values(array_filter($proposal->conflicts, static fn (array $conflict): bool => $conflict['kind'] === 'corroboration_mismatch')),
                'dimension',
            ),
        );
    }

    /**
     * `incomplete_projection_audit` names one specific failure: the field-decision
     * audit does not explain the items the projection produced. It is not a synonym
     * for "this projection has conflicts" — those are appended to the staging reasons
     * in their own right. Reporting both put the reason on 100% of the recovered
     * rehearsal's 531 pending proposals, which hid the class each one actually
     * belongs to from the §9 census.
     */
    #[Test]
    public function a_proposal_staged_for_conflicts_alone_is_not_also_reported_as_an_incomplete_audit(): void
    {
        $service = ChurchService::factory()->create();

        $this->ingestItems($service, ChurchServiceSource::Email, [
            $this->item(1, 'songs', 'Come Thou Fount', 'come-thou-fount'),
        ], processingFingerprint: [
            'format' => 'email-plan',
            'version' => 2,
            'unattended_content_finalization' => false,
        ]);

        $kinds = array_column($service->fresh()->mergeProposals()->latest('id')->firstOrFail()->conflicts, 'kind');

        $this->assertContains('uncorroborated_content_dimension', $kinds);
        $this->assertNotContains('incomplete_projection_audit', $kinds);
    }

    #[Test]
    public function incomplete_source_records_are_retained_but_never_contribute_to_projection(): void
    {
        $service = ChurchService::factory()->create();
        $normalizer = app(ChurchServiceAssertionNormalizer::class);

        app(IngestChurchServiceSourceRevision::class)->execute($service, new ChurchServiceSourceRevision(
            source: ChurchServiceSource::Email,
            sourceKey: 'complete-message|morning:2026-07-12',
            inputHash: hash('sha256', 'complete-message'),
            assertions: $normalizer->normalize([
                $this->item(1, 'custom', 'Welcome', 'welcome'),
                $this->item(2, 'custom', 'Sermon', 'sermon'),
            ], ChurchServiceEvidenceKind::Planned),
            processingFingerprint: ['format' => 'test', 'version' => 1],
        ));

        app(IngestChurchServiceSourceRevision::class)->execute($service, new ChurchServiceSourceRevision(
            source: ChurchServiceSource::Email,
            sourceKey: 'partial-message|morning:2026-07-12',
            inputHash: hash('sha256', 'partial-message'),
            assertions: $normalizer->normalize([
                $this->item(1, 'songs', 'Supporting hymn', 'supporting hymn'),
            ], ChurchServiceEvidenceKind::Planned),
            processingFingerprint: ['format' => 'test', 'version' => 1],
            payloadComplete: false,
        ), project: false);

        $records = $this->loadedRecords($service);
        $projection = app(ChurchServiceProjector::class)->project($records);

        $this->assertCount(2, $records);
        $this->assertSame(['Welcome', 'Sermon'], array_column($projection->items, 'title'));
        $this->assertTrue(app(ChurchServiceProjector::class)->hasCompleteAudit(
            app(ChurchServiceProjector::class)->activeSourceRecords($records),
            $projection,
        ));
    }

    #[Test]
    public function projection_policy_version_is_disjoint_from_processing_fingerprints(): void
    {
        $service = ChurchService::factory()->create();
        $this->ingest($service, ChurchServiceSource::Email);
        $this->ingest($service, ChurchServiceSource::Livestream);
        $records = $this->loadedRecords($service);
        $processingFingerprints = $this->storedProcessingFingerprints($service);

        // §9.4's loop advances the projector repeatedly over a corpus processed
        // exactly once, so re-projection must never touch media, a queue or a
        // provider. These fakes are the regression guard, not decoration.
        Bus::fake();
        Queue::fake();
        Http::preventStrayRequests();
        Event::fake();

        $defaultProjector = app(ChurchServiceProjector::class);
        $changedPolicyProjector = new ChurchServiceProjector(
            app(ChurchServiceSourceRevisionLineageInspector::class),
            app(ScriptureReferenceResolver::class),
            ChurchServiceProjector::PROJECTION_POLICY_VERSION + 1,
        );

        $defaultProjection = $defaultProjector->project($records);
        $changedProjection = $changedPolicyProjector->project($records);

        Bus::assertNothingDispatched();
        Queue::assertNothingPushed();

        $this->assertNotSame($defaultProjection->policyFingerprint, $changedProjection->policyFingerprint);
        $this->assertSame($defaultProjection->items, $changedProjection->items);
        $this->assertSame($defaultProjection->hash, $changedProjection->hash);

        // Re-read from the database: comparing the same in-memory models to
        // themselves could not detect a write.
        $this->assertSame($processingFingerprints, $this->storedProcessingFingerprints($service));
    }

    #[Test]
    public function projecting_already_active_records_is_the_same_as_projecting_every_revision(): void
    {
        $service = ChurchService::factory()->create();
        $normalizer = app(ChurchServiceAssertionNormalizer::class);

        foreach (['Welcome', 'Welcome Everyone'] as $title) {
            $assertions = $normalizer->normalize(
                [$this->item(1, 'custom', $title, Str::slug($title))],
                ChurchServiceEvidenceKind::Planned,
            );

            app(IngestChurchServiceSourceRevision::class)->execute($service, new ChurchServiceSourceRevision(
                source: ChurchServiceSource::Email,
                sourceKey: 'message-1|corrected',
                inputHash: CanonicalJson::hash($assertions),
                assertions: $assertions,
                processingFingerprint: ['format' => 'test', 'version' => 1],
            ));
        }

        $projector = app(ChurchServiceProjector::class);
        $records = $this->loadedRecords($service);

        $this->assertCount(2, $records);

        $fromEveryRevision = $projector->project($records);
        $fromActiveRevisions = $projector->project($projector->activeSourceRecords($records));

        $this->assertSame(['Welcome Everyone'], array_column($fromEveryRevision->items, 'title'));
        $this->assertSame($fromEveryRevision->hash, $fromActiveRevisions->hash);
        $this->assertSame($fromEveryRevision->fieldDecisions, $fromActiveRevisions->fieldDecisions);
        $this->assertTrue($projector->hasCompleteAudit($projector->activeSourceRecords($records), $fromActiveRevisions));
    }

    /**
     * W10 (12-03): the source projects a livestream item's segments by local row id and the destination
     * by the portable key the bundle carries, so the same evidence hashed differently on each side.
     */
    #[Test]
    public function a_livestream_items_segments_hash_by_portable_key_whether_stored_by_id_or_key(): void
    {
        $run = MediaProcessingLog::factory()->create();
        $segments = collect([4, 7])->map(fn (int $index): LivestreamSegment => LivestreamSegment::factory()
            ->forProcessingLog($run->id)->withIndex($index)->create());
        $service = ChurchService::factory()->create();
        $item = [
            ...$this->item(1, 'custom', 'Faith, Love and Hope', 'faith love and hope'),
            'section_type' => 'sermon',
            'metadata' => ['livestream_projection' => [
                'source_segment_ids' => $segments->pluck('id')->all(),
                'confidence_level' => 'high',
                'needs_manual_review' => false,
            ]],
        ];
        $this->ingestItems($service, ChurchServiceSource::Livestream, [$item], ChurchServiceEvidenceKind::Observed);

        $projector = app(ChurchServiceProjector::class);
        $records = $this->loadedRecords($service);
        $portable = $records->map(function (ChurchServiceSourceRecord $record) use ($run, $segments): ChurchServiceSourceRecord {
            $copy = clone $record;
            $copy->setRelation('assertions', $record->assertions->map(function (ChurchServiceItemAssertion $assertion) use ($copy, $run, $segments): ChurchServiceItemAssertion {
                $metadata = $assertion->metadata;
                unset($metadata['livestream_projection']['source_segment_ids']);
                $metadata['livestream_projection']['source_segment_keys'] = $segments
                    ->map(fn (LivestreamSegment $segment): string => "{$run->processing_id}:segment:{$segment->segment_index}")
                    ->all();

                return (clone $assertion)->forceFill(['metadata' => $metadata])->setRelation('sourceRecord', $copy);
            }));

            return $copy;
        });

        $this->assertSame($projector->project($records)->hash, $projector->project($portable)->hash);
        $this->assertSame(
            $segments->pluck('id')->all(),
            $projector->project($records)->items[0]['metadata']['livestream_projection']['source_segment_ids'],
            'Persisted items keep their local segment ids; only the hash reads them as keys.',
        );
    }

    #[Test]
    public function recorded_song_title_replaces_email_instructions_but_keeps_the_email_line(): void
    {
        $service = ChurchService::factory()->create();
        $line = 'NIP Your Word (well-known tune please)';
        $this->ingestItems($service, ChurchServiceSource::Email, [
            [...$this->item(1, 'songs', $line, 'your word'), 'source_title' => $line],
        ]);
        $this->ingestItems($service, ChurchServiceSource::Livestream, [
            $this->item(1, 'songs', 'Your Word', 'your word'),
        ], ChurchServiceEvidenceKind::Observed);

        $items = app(ChurchServiceProjector::class)->project($this->loadedRecords($service))->items;
        $this->assertSame(['Your Word'], array_column($items, 'title'));
        $this->assertSame($line, $items[0]['source_title']);
    }

    #[Test]
    #[DataProvider('numberedSlideTitles')]
    public function an_openlp_song_displays_the_number_from_its_own_matching_key(string $title, string $key, string $expected): void
    {
        $service = ChurchService::factory()->create();
        $this->ingestItems($service, ChurchServiceSource::OpenLp, [
            [...$this->item(1, 'songs', $title, $key), 'source_title' => $title],
        ]);

        $items = app(ChurchServiceProjector::class)->project($this->loadedRecords($service))->items;
        $this->assertSame([$expected], array_column($items, 'title'));
        $this->assertSame($title, $items[0]['source_title']);
    }

    /** @return array<string, array{string, string, string}> */
    public static function numberedSlideTitles(): array
    {
        return [
            'number first' => ['#843 Jesus I My Cross Have Taken', '843 jesus i my cross have taken', 'Jesus I My Cross Have Taken #843'],
            'number last in key' => ['#103b Praise My Soul', 'praise my soul 103b', 'Praise My Soul #103B'],
            'absent from title' => ['This Is The Day', 'this is the day 234', 'This Is The Day #234'],
            'conflicting number' => ['#449 What Kind Of Love', 'what kind of love 499', '#449 What Kind Of Love'],
            'different words' => ['#123 God Is Good', '123 god is great', '#123 God Is Good'],
            'already numbered' => ['What Kind Of Love #449', 'what kind of love 499', 'What Kind Of Love #449'],
            'number in title' => ['Psalm 23', 'psalm 23', 'Psalm 23'],
            'psalm reference' => ['Psalm', 'psalm 23', 'Psalm'],
            'count before title' => ['Reasons', '1000 reasons', 'Reasons'],
            'multiple numbers' => ['#123 Amazing Grace #456', '123 amazing grace 456', '#123 Amazing Grace #456'],
        ];
    }

    #[Test]
    public function recorded_song_retains_the_number_in_its_catalogue_key_when_replacing_email_notes(): void
    {
        $service = ChurchService::factory()->create();
        $this->ingestItems($service, ChurchServiceSource::Email, [
            $this->item(1, 'songs', '586 Let Love Be Found Among Us (well-known tune please)', 'let love be found among us 586'),
            $this->item(2, 'songs', '843 Jesus I My Cross Have Taken', '843 jesus i my cross have taken'),
            $this->item(3, 'songs', 'Praise My Soul', 'praise my soul 103b'),
        ]);
        $this->ingestItems($service, ChurchServiceSource::Livestream, [
            $this->item(1, 'songs', 'Let Love Be Found Among Us', 'let love be found among us 586'),
            $this->item(2, 'songs', 'Jesus I My Cross Have Taken', '843 jesus i my cross have taken'),
            $this->item(3, 'songs', 'Praise My Soul', 'praise my soul 103b'),
        ], ChurchServiceEvidenceKind::Observed);

        $items = app(ChurchServiceProjector::class)->project($this->loadedRecords($service))->items;
        $this->assertSame(['Let Love Be Found Among Us #586', 'Jesus I My Cross Have Taken #843', 'Praise My Soul #103B'], array_column($items, 'title'));
    }

    #[Test]
    public function recorded_hymn_number_joins_only_the_matching_numbered_slide(): void
    {
        $service = ChurchService::factory()->create();
        $song = Song::factory()->create();
        $this->ingestItems($service, ChurchServiceSource::OpenLp, [
            [...$this->item(1, 'songs', 'Now To Him #900', 'now to him 900'), 'song_id' => $song->id],
        ]);
        $this->ingestItems($service, ChurchServiceSource::Livestream, [
            ['position' => 1, 'type' => 'songs', 'title' => 'Hymn 901'],
            ['position' => 2, 'type' => 'songs', 'title' => 'Hymn 900'],
        ], ChurchServiceEvidenceKind::Observed);

        $items = app(ChurchServiceProjector::class)->project($this->loadedRecords($service))->items;
        $this->assertEqualsCanonicalizing(['Hymn 901', 'Now To Him #900'], array_column($items, 'title'));
        $this->assertSame($song->id, collect($items)->firstWhere('title', 'Now To Him #900')['song_id']);
    }

    /** @return Collection<int, ChurchServiceSourceRecord> */
    private function loadedRecords(ChurchService $service): Collection
    {
        return ChurchServiceSourceRecord::query()
            ->whereBelongsTo($service, 'churchService')
            ->with('assertions.sourceRecord')
            ->get();
    }

    /** @return list<array<string, mixed>> */
    private function storedProcessingFingerprints(ChurchService $service): array
    {
        return ChurchServiceSourceRecord::query()
            ->whereBelongsTo($service, 'churchService')
            ->orderBy('id')
            ->pluck('processing_fingerprint')
            ->all();
    }

    #[Test]
    public function an_identical_revision_is_a_complete_no_op(): void
    {
        $service = ChurchService::factory()->create();
        $action = app(IngestChurchServiceSourceRevision::class);
        $revision = $this->revision(ChurchServiceSource::Email);

        $first = $action->execute($service, $revision);
        $canonicalRevision = $service->fresh()->canonical_revision;
        $second = $action->execute($service, $revision);

        $this->assertTrue($first->wasCreated);
        $this->assertFalse($second->wasCreated);
        $this->assertSame($first->sourceRecord->id, $second->sourceRecord->id);
        $this->assertSame($canonicalRevision, $service->fresh()->canonical_revision);
    }

    #[Test]
    public function explicit_revision_lineage_wins_when_capture_times_match(): void
    {
        $service = ChurchService::factory()->create();
        $capturedAt = now();
        $original = ChurchServiceSourceRecord::factory()->for($service, 'churchService')->create([
            'source' => ChurchServiceSource::Email,
            'source_key' => 'message-1|morning:2026-07-29',
            'revision_hash' => str_repeat('f', 64),
            'captured_at' => $capturedAt,
        ]);
        $correction = ChurchServiceSourceRecord::factory()->for($service, 'churchService')->create([
            'source' => ChurchServiceSource::Email,
            'source_key' => 'message-1|morning:2026-07-29',
            'revision_hash' => str_repeat('0', 64),
            'supersedes_id' => $original->id,
            'captured_at' => $capturedAt,
        ]);
        ChurchServiceItemAssertion::factory()->for($original, 'sourceRecord')->create([
            'assertion_key' => 'original-sermon',
            'title' => 'Original sermon',
            'normalized_title' => 'original sermon',
        ]);
        ChurchServiceItemAssertion::factory()->for($correction, 'sourceRecord')->create([
            'assertion_key' => 'corrected-sermon',
            'title' => 'Corrected sermon',
            'normalized_title' => 'corrected sermon',
        ]);

        $projection = app(ChurchServiceProjector::class)->project(
            $service->sourceRecords()->with(['assertions', 'assertions.sourceRecord'])->get(),
        );

        $this->assertSame(['Corrected sermon'], array_column($projection->items, 'title'));
    }

    #[Test]
    public function it_rejects_multiple_active_leaves_in_a_projection_lineage(): void
    {
        $service = ChurchService::factory()->create();
        ChurchServiceSourceRecord::factory()->for($service, 'churchService')->create([
            'source' => ChurchServiceSource::Email,
            'source_key' => 'message-1',
            'revision_hash' => str_repeat('a', 64),
        ]);
        ChurchServiceSourceRecord::factory()->for($service, 'churchService')->create([
            'source' => ChurchServiceSource::Email,
            'source_key' => 'message-1',
            'revision_hash' => str_repeat('b', 64),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('exactly one active leaf');

        app(ChurchServiceProjector::class)->project($service->sourceRecords()->with('assertions.sourceRecord')->get());
    }

    #[Test]
    public function it_rejects_a_projection_revision_that_supersedes_another_lineage(): void
    {
        $service = ChurchService::factory()->create();
        $predecessor = ChurchServiceSourceRecord::factory()->for($service, 'churchService')->create([
            'source' => ChurchServiceSource::Email,
            'source_key' => 'message-1',
            'revision_hash' => str_repeat('a', 64),
        ]);
        ChurchServiceSourceRecord::factory()->for($service, 'churchService')->create([
            'source' => ChurchServiceSource::Email,
            'source_key' => 'message-2',
            'revision_hash' => str_repeat('b', 64),
            'supersedes_id' => $predecessor->id,
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('different source lineage');

        app(ChurchServiceProjector::class)->project($service->sourceRecords()->with('assertions.sourceRecord')->get());
    }

    #[Test]
    public function a_manual_revision_is_the_complete_projection_and_content_authority(): void
    {
        $service = ChurchService::factory()->create();
        $this->ingest($service, ChurchServiceSource::Livestream);
        $this->ingest($service, ChurchServiceSource::Email);

        $manualRevision = new ChurchServiceSourceRevision(
            source: ChurchServiceSource::Manual,
            sourceKey: 'review-1',
            inputHash: hash('sha256', 'review-1'),
            assertions: app(ChurchServiceAssertionNormalizer::class)->normalize([
                $this->item(1, 'custom', 'Reviewed sermon', 'reviewed-sermon'),
            ], ChurchServiceEvidenceKind::Manual),
            processingFingerprint: ['format' => 'test', 'version' => 1],
            serviceContent: [
                'summary' => 'Reviewed summary',
                'notices' => [['title' => 'Reviewed notice', 'details' => null]],
                'chapter_markers' => [],
            ],
        );

        app(IngestChurchServiceSourceRevision::class)->execute($service, $manualRevision);

        $service->refresh();
        $this->assertSame('manual', $service->source_summary);
        $this->assertSame('Reviewed summary', $service->summary);
        $this->assertSame(['Reviewed sermon'], $service->items()->pluck('title')->all());
        $this->assertSame(
            ChurchServiceOccurrenceState::ManuallyConfirmed,
            $service->items()->firstOrFail()->occurrence_state,
        );
    }

    private function ingest(ChurchService $service, ChurchServiceSource $source): void
    {
        app(IngestChurchServiceSourceRevision::class)->execute(
            $service,
            $this->revision($source, (string) $service->getKey()),
        );
    }

    /**
     * Found by the 2026-08-11 Email staging run, which lost service 2018-09-23 to
     * `SQLSTATE[22001] Data too long for column 'canonical_identity'` after that
     * service's run had already begun writing.
     *
     * The source is a conversational note, not an order of service, and the parser
     * read one 265-character line as an item title. `canonical_identity` is
     * composed from that title but stored in a `varchar(255)`, so an unbounded
     * input reached a bounded column and took the whole service down with it.
     */
    #[Test]
    public function a_title_that_fits_but_whose_identity_would_not_still_projects(): void
    {
        $service = ChurchService::factory()->create();
        // Fits `title` at 250 characters; `custom:` + the title + `#1` does not fit
        // `canonical_identity`. This is the exact shape that lost 2018-09-23.
        $title = rtrim(mb_substr(str_repeat('downloaded on my laptop shall I bring it or send the links ', 6), 0, 250));

        $this->ingestItems($service, ChurchServiceSource::Email, [
            ['position' => 1, 'type' => 'custom', 'title' => $title, 'source_title' => $title],
        ]);

        $item = $service->items()->sole();

        $this->assertGreaterThan(248, mb_strlen($title));
        $this->assertLessThanOrEqual(255, mb_strlen((string) $item->canonical_identity));
        $this->assertSame($title, $item->title, 'A title that fits its column must survive untouched.');
    }

    /**
     * The adjacent crash the same corpus will reach eventually: a title longer than
     * the column that stores it. Bounded at the normalizer, which is the one place
     * every source's items pass through.
     */
    #[Test]
    public function a_title_longer_than_its_own_column_is_bounded_rather_than_lost(): void
    {
        $service = ChurchService::factory()->create();
        $title = 'Peter I have 2 videos from YouTube for my talk and I have them '
            .str_repeat('downloaded on my laptop shall I bring it or send the links ', 5);

        $this->ingestItems($service, ChurchServiceSource::Email, [
            ['position' => 1, 'type' => 'custom', 'title' => $title, 'source_title' => $title],
        ]);

        $item = $service->items()->sole();

        $this->assertGreaterThan(255, mb_strlen($title));
        $this->assertLessThanOrEqual(255, mb_strlen((string) $item->title));
        $this->assertLessThanOrEqual(255, mb_strlen((string) $item->canonical_identity));
        $this->assertStringStartsWith('Peter I have 2 videos', (string) $item->title);
    }

    /**
     * Truncation alone would collide: two long titles sharing a prefix would claim
     * one identity and be projected as the same item.
     */
    #[Test]
    public function two_long_titles_sharing_a_prefix_keep_distinct_identities(): void
    {
        $service = ChurchService::factory()->create();
        $prefix = str_repeat('the same opening words repeated at length ', 8);

        $this->ingestItems($service, ChurchServiceSource::Email, [
            ['position' => 1, 'type' => 'custom', 'title' => $prefix.'first ending', 'source_title' => $prefix.'first ending'],
            ['position' => 2, 'type' => 'custom', 'title' => $prefix.'second ending', 'source_title' => $prefix.'second ending'],
        ]);

        $identities = $service->items()->orderBy('position')->pluck('canonical_identity')->all();

        $this->assertCount(2, $identities);
        $this->assertNotSame($identities[0], $identities[1]);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function ingestItems(
        ChurchService $service,
        ChurchServiceSource $source,
        array $items,
        ChurchServiceEvidenceKind $evidenceKind = ChurchServiceEvidenceKind::Planned,
        array $processingFingerprint = ['format' => 'test', 'version' => 1],
    ): void {
        app(IngestChurchServiceSourceRevision::class)->execute(
            $service,
            new ChurchServiceSourceRevision(
                source: $source,
                sourceKey: "{$source->value}-{$service->getKey()}",
                inputHash: CanonicalJson::hash($items),
                assertions: app(ChurchServiceAssertionNormalizer::class)->normalize($items, $evidenceKind),
                processingFingerprint: $processingFingerprint,
            ),
        );
    }

    private function revision(ChurchServiceSource $source, string $keySuffix = 'default'): ChurchServiceSourceRevision
    {
        $items = match ($source) {
            ChurchServiceSource::Email => [
                $this->item(1, 'songs', 'Email song title', 'opening-song'),
                $this->item(2, 'custom', 'Email sermon title', 'sermon'),
            ],
            ChurchServiceSource::OpenLp => [
                $this->item(1, 'songs', 'OpenLP song title', 'opening-song'),
                $this->item(2, 'bibles', 'John 3:16', 'john 3:16'),
            ],
            ChurchServiceSource::Livestream => [
                $this->item(1, 'custom', 'Welcome', 'welcome'),
                $this->item(2, 'songs', 'Observed song title', 'opening-song'),
                $this->item(3, 'custom', 'Observed sermon title', 'sermon'),
            ],
            ChurchServiceSource::Manual => [],
        };
        $evidenceKind = $source === ChurchServiceSource::Livestream
            ? ChurchServiceEvidenceKind::Observed
            : ChurchServiceEvidenceKind::Planned;
        $assertions = app(ChurchServiceAssertionNormalizer::class)->normalize($items, $evidenceKind);

        return new ChurchServiceSourceRevision(
            source: $source,
            sourceKey: "{$source->value}-{$keySuffix}",
            inputHash: CanonicalJson::hash($items),
            assertions: $assertions,
            processingFingerprint: ['format' => 'test', 'version' => 1],
            serviceContent: $source === ChurchServiceSource::Livestream ? [
                'summary' => 'Projected summary',
                'notices' => [['title' => 'Notice', 'details' => 'Details']],
                'chapter_markers' => [['title' => 'Sermon', 'start_time' => 100.0, 'end_time' => 200.0]],
            ] : null,
        );
    }

    /**
     * @return array{position: int, type: string, title: string, source_title: string, canonical_identity: string, song_canonical_key?: string}
     */
    private function item(int $position, string $type, string $title, string $identity): array
    {
        $item = [
            'position' => $position,
            'type' => $type,
            'title' => $title,
            'source_title' => $identity,
            'canonical_identity' => $identity,
        ];

        if ($type === 'songs') {
            $item['song_canonical_key'] = $identity;
        }

        return $item;
    }

    /**
     * @return list<list<ChurchServiceSource>>
     */
    private function sourcePermutations(): array
    {
        $email = ChurchServiceSource::Email;
        $openLp = ChurchServiceSource::OpenLp;
        $livestream = ChurchServiceSource::Livestream;

        return [
            [$email, $openLp, $livestream],
            [$email, $livestream, $openLp],
            [$openLp, $email, $livestream],
            [$openLp, $livestream, $email],
            [$livestream, $email, $openLp],
            [$livestream, $openLp, $email],
        ];
    }
}
