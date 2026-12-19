<?php

declare(strict_types=1);

namespace Tests\Integration\Actions;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Data\ChurchServiceSourceRevision;
use App\Enums\ChurchServiceEvidenceKind;
use App\Enums\ChurchServiceProposalStatus;
use App\Enums\ChurchServiceSource;
use App\Models\ChurchService;
use App\Models\Song;
use App\Services\ChurchService\ChurchServiceAssertionNormalizer;
use App\Support\CanonicalJson;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * An email item that is not a song joins the livestream section of the same type in its slot, so
 * the weekly projection shows one prayer, one sermon and one talk rather than the email's line
 * beside the recording's. The joined row takes the recording's title: the email's line is a plan,
 * usually a label or a planning note (decided 2026-12-18).
 */
class IngestChurchServiceItemSlotsTest extends TestCase
{
    use DatabaseTransactions;

    /** @var array<string, Song> */
    private array $songs = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['First', 'Second', 'Third'] as $title) {
            $this->songs[$title] = Song::factory()->create(['title' => "{$title} Song", 'alternate_title' => null, 'praise_number' => null]);
        }
    }

    #[Test]
    public function a_matched_talk_distinguishes_the_prayers_on_either_side(): void
    {
        $service = $this->service();

        $this->openLp($service, ['First', 'Second']);
        $this->livestream($service, ['First', ['prayer', 'Prayer of confession'], ['short_talk', 'The sea'], ['prayer', 'Prayer of thanksgiving'], 'Second']);
        $this->email($service, ['First', ['prayer', 'Prayer one'], ['short_talk', 'Children’s focus'], ['prayer', 'Prayer two'], 'Second']);

        $this->assertApplied($service, ['First Song', 'Prayer of confession', 'The sea', 'Prayer of thanksgiving', 'Second Song']);
    }

    #[Test]
    public function a_matched_talk_does_not_resolve_two_prayers_on_the_same_side(): void
    {
        $service = $this->service();

        $this->openLp($service, ['First', 'Second']);
        $this->livestream($service, ['First', ['prayer', 'Confession'], ['prayer', 'Thanksgiving'], ['short_talk', 'The sea'], 'Second']);
        $this->email($service, ['First', ['prayer', 'Prayer one'], ['short_talk', 'Children’s focus'], ['prayer', 'Prayer two'], 'Second']);

        $this->assertContains('Prayer one', $this->projectedTitles($service));
        $this->assertContains('Prayer two', $this->projectedTitles($service));
    }

    #[Test]
    public function bare_email_labels_join_the_recorded_sections_and_take_their_titles(): void
    {
        $service = $this->service();

        $this->openLp($service, ['First', 'Second']);
        $this->livestream($service, [['welcome', 'Welcome'], 'First', ['prayer', 'Opening prayer'], 'Second', ['sermon', 'How Great Is Your God?']]);
        $this->email($service, [['welcome', 'Welcome and any notices'], 'First', ['prayer', 'Prayer'], 'Second', ['sermon', 'Sermon']]);

        $this->assertApplied($service, ['Welcome', 'First Song', 'Opening prayer', 'Second Song', 'How Great Is Your God?']);
    }

    #[Test]
    public function a_named_email_item_still_takes_the_recorded_title(): void
    {
        $service = $this->service();

        $this->openLp($service, ['First', 'Second']);
        $this->livestream($service, ['First', ['short_talk', 'A story about the sea'], 'Second']);
        $this->email($service, ['First', ['short_talk', "Children's talk – LE (see PP presentation)"], 'Second']);

        $this->assertApplied($service, ['First Song', 'A story about the sea', 'Second Song']);
    }

    #[Test]
    public function the_join_works_whichever_source_arrives_last(): void
    {
        $service = $this->service();

        $this->email($service, ['First', ['prayer', 'Prayer'], 'Second']);
        $this->openLp($service, ['First', 'Second']);
        $this->livestream($service, ['First', ['prayer', 'Prayer for the church'], 'Second']);

        $this->assertApplied($service, ['First Song', 'Prayer for the church', 'Second Song']);
    }

    #[Test]
    public function two_recorded_items_of_the_type_leave_the_email_item_apart(): void
    {
        $service = $this->service();

        $this->openLp($service, ['First', 'Second']);
        $this->livestream($service, ['First', ['prayer', 'Prayer of confession'], ['prayer', 'Prayer for the world'], 'Second']);
        $this->email($service, ['First', ['prayer', 'Prayer'], 'Second']);

        $this->assertContains('Prayer', $this->projectedTitles($service));
        $this->assertContains('Prayer of confession', $this->projectedTitles($service));
    }

    #[Test]
    public function a_different_type_in_the_slot_leaves_the_email_item_apart(): void
    {
        $service = $this->service();

        $this->openLp($service, ['First', 'Second']);
        $this->livestream($service, ['First', ['sermon', 'Living hope'], 'Second']);
        $this->email($service, ['First', ['prayer', 'Prayer'], 'Second']);

        $this->assertSame(['First Song', 'Living hope', 'Prayer', 'Second Song'], $this->sorted($this->projectedTitles($service)));
    }

    #[Test]
    public function a_reading_of_another_passage_is_not_joined(): void
    {
        $service = $this->service();

        $this->openLp($service, ['First', 'Second']);
        $this->livestream($service, ['First', ['bible_reading', 'Matthew 2:13-23'], 'Second']);
        $this->email($service, ['First', ['bible_reading', 'Bible Reading: Luke 24:13-35'], 'Second']);

        $this->assertCount(4, $this->projectedTitles($service));
    }

    #[Test]
    public function readings_are_left_to_the_passage_join(): void
    {
        $service = $this->service();

        $this->openLp($service, ['First', 'Second']);
        $this->livestream($service, ['First', ['bible_reading', "Isaiah's prophecy"], 'Second']);
        $this->email($service, ['First', ['bible_reading', 'Reading: Isaiah 9:1-7 – Ann'], 'Second']);

        $this->assertCount(4, $this->projectedTitles($service));
    }

    #[Test]
    public function joins_that_would_reverse_the_recorded_order_are_not_made(): void
    {
        $service = $this->service();

        $this->openLp($service, ['First', 'Second']);
        $this->livestream($service, ['First', ['prayer', 'Opening prayer'], ['notices', 'Church notices'], 'Second']);
        $this->email($service, ['First', ['notices', 'Notices'], ['prayer', 'Prayer'], 'Second']);

        $this->assertCount(6, $this->projectedTitles($service));
        $this->assertSame(0, $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->count());
    }

    #[Test]
    public function sermon_and_talk_rows_take_the_recorded_titles(): void
    {
        $service = $this->service();

        $this->openLp($service, ['First', 'Second', 'Third']);
        $this->livestream($service, ['First', ['short_talk', 'G is for Goat'], 'Second', ['sermon', 'Deacons: servants who strengthen the church'], 'Third']);
        $this->email($service, ['First', ['short_talk', "Children's talk – G is for…"], 'Second', ['sermon', 'Sermon: Deacons'], 'Third']);

        $this->assertApplied($service, ['First Song', 'G is for Goat', 'Second Song', 'Deacons: servants who strengthen the church', 'Third Song']);
    }

    #[Test]
    public function an_untyped_email_item_is_not_joined_by_guesswork(): void
    {
        $service = $this->service();

        $this->openLp($service, ['First', 'Second']);
        $this->livestream($service, ['First', ['prayer', 'Opening prayer'], 'Second']);
        $this->email($service, ['First', ['other', 'Prayer'], 'Second']);

        $this->assertCount(4, $this->projectedTitles($service));
    }

    private function service(): ChurchService
    {
        return ChurchService::factory()->create(['service' => 'morning']);
    }

    /** @param list<string> $titles */
    private function assertApplied(ChurchService $service, array $titles): void
    {
        $service->refresh();
        $this->assertSame(0, $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->count());
        $this->assertSame($titles, $service->items()->orderBy('position')->pluck('title')->all());
    }

    /**
     * The projection's titles, whether it applied or staged.
     *
     * @return list<string>
     */
    private function projectedTitles(ChurchService $service): array
    {
        $proposal = $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->latest('id')->first();

        return $proposal === null
            ? $service->items()->orderBy('position')->pluck('title')->all()
            : array_column($proposal->proposed_items, 'title');
    }

    /**
     * @param  list<string>  $titles
     * @return list<string>
     */
    private function sorted(array $titles): array
    {
        sort($titles);

        return $titles;
    }

    /** @param list<string> $songs */
    private function openLp(ChurchService $service, array $songs): void
    {
        $items = [];
        foreach ($songs as $index => $name) {
            $items[] = ['position' => $index + 1, 'type' => 'song', 'title' => $this->songs[$name]->title, 'song_id' => $this->songs[$name]->id];
        }

        $this->ingest($service, ChurchServiceSource::OpenLp, $items, ChurchServiceEvidenceKind::Planned, ['format' => 'test', 'version' => 1]);
    }

    /** @param list<string|array{0: string, 1: string}> $order */
    private function livestream(ChurchService $service, array $order): void
    {
        $this->ingest($service, ChurchServiceSource::Livestream, $this->items($order, [
            'livestream_processing_id' => 'run-'.$service->id,
        ]), ChurchServiceEvidenceKind::Observed, ['format' => 'livestream-projection', 'version' => 1]);
    }

    /** @param list<string|array{0: string, 1: string}> $order */
    private function email(ChurchService $service, array $order): void
    {
        $this->ingest($service, ChurchServiceSource::Email, $this->items($order, []), ChurchServiceEvidenceKind::Planned, [
            'format' => 'email-plan',
            'version' => 2,
            'unattended_content_finalization' => true,
        ]);
    }

    /**
     * @param  list<string|array{0: string, 1: string}>  $order  A song name, or a section type and title.
     * @param  array<string, mixed>  $extra
     * @return list<array<string, mixed>>
     */
    private function items(array $order, array $extra): array
    {
        $items = [];
        foreach ($order as $index => $entry) {
            $items[] = is_string($entry)
                ? ['position' => $index + 1, 'type' => 'song', 'section_type' => 'song', 'title' => $this->songs[$entry]->title, 'song_id' => $this->songs[$entry]->id, ...$extra]
                : [
                    'position' => $index + 1,
                    'type' => $entry[0] === 'bible_reading' ? 'bibles' : 'custom',
                    'section_type' => $entry[0],
                    'title' => $entry[1],
                    'source_title' => $entry[1],
                    // Adapters state the passage they read; the normalizer never parses it from a title.
                    'scripture_reference' => preg_match('/\b(?:[1-3] )?[A-Z][a-z]+ \d+:\d+(?:-\d+)?/', $entry[1], $match) === 1 ? $match[0] : null,
                    ...$extra,
                ];
        }

        return $items;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $fingerprint
     */
    private function ingest(ChurchService $service, ChurchServiceSource $source, array $items, ChurchServiceEvidenceKind $kind, array $fingerprint): void
    {
        app(IngestChurchServiceSourceRevision::class)->execute(
            $service,
            new ChurchServiceSourceRevision(
                source: $source,
                sourceKey: "{$source->value}-{$service->getKey()}",
                inputHash: CanonicalJson::hash($items),
                assertions: app(ChurchServiceAssertionNormalizer::class)->normalize($items, $kind),
                processingFingerprint: $fingerprint,
            ),
        );
    }
}
