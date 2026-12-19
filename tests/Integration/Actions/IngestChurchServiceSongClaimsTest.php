<?php

declare(strict_types=1);

namespace Tests\Integration\Actions;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Data\ChurchServiceSourceRevision;
use App\Enums\ChurchServiceEvidenceKind;
use App\Enums\ChurchServiceProposalStatus;
use App\Enums\ChurchServiceSource;
use App\Models\ChurchService;
use App\Models\ChurchServiceMergeProposal;
use App\Models\Song;
use App\Services\ChurchService\ChurchServiceAssertionNormalizer;
use App\Services\ChurchService\ChurchServiceProjector;
use App\Services\ChurchService\SourceAdapters\LivestreamSourceAdapter;
use App\Support\CanonicalJson;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A below-threshold email plan is checked claim by claim against the sources that witness the
 * whole song list (OpenLP, a full livestream), in ordinary weekly ingestion. A claim is a song
 * the email names, with any position its wording states. See the service review plan of
 * 2026-12-12 and HIR-D8 (§2.5): a source proves only what it witnesses.
 */
class IngestChurchServiceSongClaimsTest extends TestCase
{
    use DatabaseTransactions;

    /** @var array<string, Song> */
    private array $songs = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Opening', 'Middle', 'Grace', 'Bread'] as $title) {
            $this->songs[$title] = Song::factory()->create(['title' => "{$title} Hymn", 'alternate_title' => null, 'praise_number' => null]);
        }
    }

    /** @return iterable<string, array{string, list<string>|null, bool}> */
    public static function delegatedSelections(): iterable
    {
        yield 'closing hymn' => ['Closing hymn – Alex to choose', ['Opening', 'Grace'], true];
        yield 'initials after an agreed hymn' => ['Song: AB to choose', ['Opening', 'Grace'], true];
        yield 'slides alone' => ['Closing hymn – Alex to choose', null, false];
        yield 'recording differs' => ['Song: AB to choose', ['Opening', 'Bread'], false];
        yield 'two remaining songs' => ['Song: AB to choose', ['Opening', 'Middle', 'Grace'], false];
        yield 'named alternative' => ['Song: AB to choose or Bread', ['Opening', 'Grace'], false];
        yield 'another service' => ['Hymn for evening service: AB to choose', ['Opening', 'Grace'], false];
    }

    /** @param list<string>|null $recording */
    #[Test]
    #[DataProvider('delegatedSelections')]
    public function a_delegated_hymn_needs_one_agreed_recorded_song(string $line, ?array $recording, bool $applies): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Grace']);
        if ($recording !== null) {
            $this->livestream($service, $recording);
        }
        $this->email($service, [['Opening', 'Opening'], [$line, null]]);

        if ($applies) {
            $this->assertApplied($service, ['Opening Hymn', 'Grace Hymn']);
        } else {
            $this->assertContains('corroboration_mismatch', array_column($this->pendingProposal($service)->conflicts, 'kind'));
        }
    }

    #[Test]
    public function crediting_a_named_person_for_a_selected_hymn_does_not_leave_the_selection_open(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Grace']);
        $this->email($service, [
            ["Final hymn: Grace Hymn (David's choice)", 'Grace'],
        ]);

        $this->assertApplied($service, ['Opening Hymn', 'Grace Hymn']);
    }

    #[Test]
    public function an_explicit_final_hymn_at_the_end_of_the_slides_applies_directly(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Grace']);
        $this->email($service, [['Final hymn: 412 Grace', 'Grace']]);

        $this->assertApplied($service, ['Opening Hymn', 'Grace Hymn']);
    }

    #[Test]
    public function the_closing_selection_applies_whichever_source_arrives_first(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->email($service, [['Final hymn: Grace', 'Grace']]);
        $this->assertSame(1, $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->count());

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Grace']);

        $this->assertApplied($service, ['Opening Hymn', 'Grace Hymn']);
    }

    #[Test]
    public function a_communion_hymn_after_the_final_hymn_applies_directly(): void
    {
        $service = ChurchService::factory()->create(['service' => 'evening']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Grace', 'Bread']);
        $this->email($service, [
            ['Final hymn for evening service – Grace', 'Grace'],
            ['Communion hymn – Bread', 'Bread'],
        ]);

        $this->assertApplied($service, ['Opening Hymn', 'Grace Hymn', 'Bread Hymn']);
    }

    #[Test]
    public function a_contiguous_run_ending_at_the_final_hymn_applies_directly(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Middle', 'Grace']);
        $this->email($service, [['Middle', 'Middle'], ['Final song: Grace', 'Grace']]);

        $this->assertApplied($service, ['Opening Hymn', 'Middle Hymn', 'Grace Hymn']);
    }

    #[Test]
    public function an_agreeing_full_livestream_is_a_second_witness_not_a_blocker(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Grace']);
        $this->livestream($service, ['Opening', 'Grace']);
        $this->email($service, [['Final hymn: Grace', 'Grace']]);

        $this->assertApplied($service, ['Opening Hymn', 'Grace Hymn']);
    }

    /**
     * A retired run's withdrawal holds no songs. It must not stand as a recording in which every
     * planned song is missing: the service projects as if that run had never reported.
     */
    #[Test]
    public function a_withdrawn_recording_is_not_a_witness_that_lacks_every_song(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->livestream($service, ['Opening', 'Grace']);
        $this->livestream($service, ['Middle'], 'retired-run');
        app(IngestChurchServiceSourceRevision::class)->execute($service, new ChurchServiceSourceRevision(
            source: ChurchServiceSource::Livestream,
            sourceKey: 'retired-run',
            inputHash: CanonicalJson::hash(['withdrawn' => 'retired-run']),
            assertions: [],
            processingFingerprint: ['format' => LivestreamSourceAdapter::WITHDRAWAL_FORMAT, 'version' => 1, 'processing_id' => 'retired-run', 'reason' => 'retired'],
        ));
        $this->email($service, [['Opening', 'Opening'], ['Final hymn: Grace', 'Grace']]);

        $this->assertApplied($service, ['Opening Hymn', 'Grace Hymn']);
    }

    /**
     * The stream is paused for communion and starts with the service, so a communion song or a song
     * sung before the service is expected to be missing from the recording. The slides still show
     * it was planned and identified.
     *
     * @return array<string, array{string}>
     */
    public static function songsSungOffStream(): array
    {
        return [
            'communion song' => ['Communion song: NIP Bread'],
            'communion hymn with a number' => ['Communion hymn. 427'],
            'song before the service' => ['Song before service – Could we have a go at Bread?'],
            'before-service note' => ['NIP Bread (Are we ready to have a go at this before the service?)'],
        ];
    }

    #[Test]
    #[DataProvider('songsSungOffStream')]
    public function a_song_sung_off_stream_on_the_slides_does_not_refute_the_recording(string $line): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Bread', 'Middle', 'Grace']);
        $this->livestream($service, ['Opening', 'Middle', 'Grace']);
        $this->email($service, [['Opening', 'Opening'], [$line, 'Bread'], ['Middle', 'Middle'], ['Grace', 'Grace']]);

        $service->refresh();
        $this->assertSame(0, $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->count());
        $this->assertContains('Bread Hymn', $service->items()->pluck('title')->all());
    }

    /**
     * Plans often give the communion song as a bare label, “Communion – NIP …” or “Communion: 1118
     * …”, which the email extraction keeps as a custom item rather than a song. It still names the
     * song the slides carry.
     *
     * @return array<string, array{string}>
     */
    public static function labelledCommunionLines(): array
    {
        return [
            'dash and NIP' => ['Communion – NIP ‘Bread Hymn’'],
            'colon and number' => ['Communion:1118 ‘Bread Hymn’'],
            'bare number' => ['Communion 426 ‘Bread Hymn’'],
        ];
    }

    #[Test]
    #[DataProvider('labelledCommunionLines')]
    public function a_communion_label_naming_a_song_joins_the_communion_song_on_the_slides(string $line): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Grace', 'Bread']);
        $this->livestream($service, ['Opening', 'Grace']);
        $this->email($service, [['Opening', 'Opening'], ['Final hymn: Grace', 'Grace'], [$line, null, 'custom']]);

        $this->assertApplied($service, ['Opening Hymn', 'Grace Hymn', 'Bread Hymn']);
    }

    #[Test]
    public function a_communion_label_without_a_song_is_not_a_song(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Grace']);
        $this->livestream($service, ['Opening', 'Grace']);
        $this->email($service, [['Opening', 'Opening'], ['Final hymn: Grace', 'Grace'], ['Communion – led by David', null, 'custom']]);

        $this->assertApplied($service, ['Opening Hymn', 'Grace Hymn', 'Communion – led by David']);
    }

    /**
     * Communion follows the service, after the stream has ended, so its song is the slides' last.
     * When a qualifying recording agrees with the email and lacks the slides' trailing songs, those
     * songs were sung off stream and say nothing about whether the email is complete.
     */
    #[Test]
    public function trailing_slides_the_agreeing_recording_lacks_were_sung_after_it_ended(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Grace', 'Bread']);
        $this->livestream($service, ['Opening', 'Grace']);
        $this->email($service, [['Opening', 'Opening'], ['Grace', 'Grace']]);

        $this->assertApplied($service, ['Opening Hymn', 'Grace Hymn', 'Bread Hymn']);
    }

    /**
     * The slides' last song was sung after the stream ended, so it follows everything recorded. A
     * recorded item only the email lists (the welcome) has no slide position to compare with it.
     */
    #[Test]
    public function the_slides_last_unrecorded_song_stays_at_the_end(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Grace', 'Bread']);
        $welcome = ['position' => 1, 'type' => 'custom', 'section_type' => 'welcome', 'title' => 'Welcome'];
        $this->ingest($service, ChurchServiceSource::Livestream, [
            [...$welcome, 'livestream_processing_id' => 'run'],
            ['position' => 2, 'type' => 'song', 'section_type' => 'song', 'title' => 'Opening Hymn', 'song_id' => $this->songs['Opening']->id, 'livestream_processing_id' => 'run'],
            ['position' => 3, 'type' => 'song', 'section_type' => 'song', 'title' => 'Grace Hymn', 'song_id' => $this->songs['Grace']->id, 'livestream_processing_id' => 'run'],
        ], ChurchServiceEvidenceKind::Observed, ['format' => 'livestream-projection', 'version' => 1]);
        $this->ingest($service, ChurchServiceSource::Email, [
            $welcome,
            ['position' => 2, 'type' => 'song', 'section_type' => 'song', 'title' => 'Opening', 'source_title' => 'Opening', 'song_id' => $this->songs['Opening']->id],
            ['position' => 3, 'type' => 'song', 'section_type' => 'song', 'title' => 'Final hymn: Grace', 'source_title' => 'Final hymn: Grace', 'song_id' => $this->songs['Grace']->id],
            ['position' => 4, 'type' => 'custom', 'section_type' => 'other', 'title' => 'Communion – NIP ‘Bread Hymn’', 'source_title' => 'Communion – NIP ‘Bread Hymn’'],
        ], ChurchServiceEvidenceKind::Planned, ['format' => 'email-plan', 'version' => 2, 'unattended_content_finalization' => false]);

        $this->assertApplied($service, ['Welcome', 'Opening Hymn', 'Grace Hymn', 'Bread Hymn']);
    }

    /** The communion song bounds nothing the recording shows, so the closing prayer still joins it. */
    #[Test]
    public function the_closing_prayer_before_the_communion_song_joins_the_recorded_prayer(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Grace', 'Bread']);
        $this->ingest($service, ChurchServiceSource::Livestream, [
            $this->recordedSong(1, 'Opening'),
            $this->recordedSong(2, 'Grace'),
            ['position' => 3, 'type' => 'custom', 'section_type' => 'prayer', 'title' => 'Benediction', 'livestream_processing_id' => 'run'],
        ], ChurchServiceEvidenceKind::Observed, ['format' => 'livestream-projection', 'version' => 1]);
        $this->email($service, [
            ['Opening', 'Opening'],
            ['Final hymn: Grace', 'Grace'],
            ['Closing prayer', null, 'prayer'],
            ['Communion – NIP ‘Bread Hymn’', null, 'custom'],
        ]);

        $this->assertApplied($service, ['Opening Hymn', 'Grace Hymn', 'Benediction', 'Bread Hymn']);
    }

    /**
     * Slides list the readings after every song. The communion song's place is given by its label,
     * so it does not dispute its order with the reading.
     */
    #[Test]
    public function the_communion_song_does_not_dispute_its_order_with_a_reading_listed_after_it(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $reading = ['type' => 'bible', 'section_type' => 'bible_reading', 'title' => 'John 3:16-21'];

        $this->ingest($service, ChurchServiceSource::OpenLp, [
            ...collect(['Opening', 'Grace', 'Bread'])->map(fn (string $song, int $index): array => ['position' => $index + 1, 'type' => 'song', 'title' => $this->songs[$song]->title, 'song_id' => $this->songs[$song]->id])->all(),
            ['position' => 4, ...$reading],
        ], ChurchServiceEvidenceKind::Planned, ['format' => 'test', 'version' => 1]);
        $this->ingest($service, ChurchServiceSource::Livestream, [
            $this->recordedSong(1, 'Opening'),
            ['position' => 2, ...$reading, 'livestream_processing_id' => 'run'],
            $this->recordedSong(3, 'Grace'),
        ], ChurchServiceEvidenceKind::Observed, ['format' => 'livestream-projection', 'version' => 1]);
        $this->ingest($service, ChurchServiceSource::Email, [
            ['position' => 1, 'type' => 'song', 'section_type' => 'song', 'title' => 'Opening', 'source_title' => 'Opening', 'song_id' => $this->songs['Opening']->id],
            ['position' => 2, ...$reading],
            ['position' => 3, 'type' => 'song', 'section_type' => 'song', 'title' => 'Final hymn: Grace', 'source_title' => 'Final hymn: Grace', 'song_id' => $this->songs['Grace']->id],
            ['position' => 4, 'type' => 'custom', 'section_type' => 'other', 'title' => 'Communion – NIP ‘Bread Hymn’', 'source_title' => 'Communion – NIP ‘Bread Hymn’'],
        ], ChurchServiceEvidenceKind::Planned, ['format' => 'email-plan', 'version' => 2, 'unattended_content_finalization' => false]);

        $service->refresh();
        $this->assertSame([], $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->pluck('conflicts')->all());
    }

    /** @return array<string, mixed> */
    private function recordedSong(int $position, string $song): array
    {
        return ['position' => $position, 'type' => 'song', 'section_type' => 'song', 'title' => $this->songs[$song]->title, 'song_id' => $this->songs[$song]->id, 'livestream_processing_id' => 'run'];
    }

    /** @return array<string, array{list<string>, ?list<string>}> */
    public static function slidesStillAsked(): array
    {
        return [
            'no recording' => [['Opening', 'Grace', 'Bread'], null],
            'extra song mid-list' => [['Opening', 'Bread', 'Grace'], ['Opening', 'Grace']],
            'recording has the extra song' => [['Opening', 'Grace', 'Bread'], ['Opening', 'Grace', 'Bread']],
            'recording disagrees with the email' => [['Opening', 'Grace', 'Bread'], ['Opening', 'Middle']],
        ];
    }

    /**
     * @param  list<string>  $slides
     * @param  ?list<string>  $recording
     */
    #[Test]
    #[DataProvider('slidesStillAsked')]
    public function trailing_slides_are_still_asked_about_without_an_agreeing_recording_that_lacks_them(array $slides, ?array $recording): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->plan($service, ChurchServiceSource::OpenLp, $slides);
        if ($recording !== null) {
            $this->livestream($service, $recording);
        }
        $this->email($service, [['Opening', 'Opening'], ['Grace', 'Grace']]);

        $this->assertContains('corroboration_mismatch', array_column($this->pendingProposal($service)->conflicts, 'kind'));
    }

    #[Test]
    public function a_communion_song_neither_recorded_nor_on_the_slides_is_still_refuted(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->livestream($service, ['Opening', 'Middle', 'Grace']);
        $this->email($service, [['Opening', 'Opening'], ['Communion song: Bread', 'Bread'], ['Middle', 'Middle'], ['Grace', 'Grace']]);

        $this->assertContains(['claim' => 'Communion song: Bread', 'verdict' => 'absent', 'witness' => 'livestream'], $this->refutedClaims($service));
    }

    #[Test]
    public function an_unlabelled_song_on_the_slides_but_not_recorded_is_still_refuted(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Bread', 'Middle', 'Grace']);
        $this->livestream($service, ['Opening', 'Middle', 'Grace']);
        $this->email($service, [['Opening', 'Opening'], ['Bread', 'Bread'], ['Middle', 'Middle'], ['Grace', 'Grace']]);

        $this->assertContains(['claim' => 'Bread', 'verdict' => 'absent', 'witness' => 'livestream'], $this->refutedClaims($service));
    }

    #[Test]
    public function a_communion_song_the_recording_did_capture_must_still_be_in_order(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Bread', 'Middle', 'Grace']);
        $this->livestream($service, ['Opening', 'Middle', 'Grace', 'Bread']);
        $this->email($service, [['Opening', 'Opening'], ['Communion song: Bread', 'Bread'], ['Middle', 'Middle'], ['Grace', 'Grace']]);

        $this->assertSame(1, $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->count());
    }

    /** @return array<string, array{string}> */
    public static function hedgedSelections(): array
    {
        return [
            'alternatives' => ['Final hymn: Grace or Bread'],
            'or inside the title' => ['436 Grace of gold or silver (well-known tune to finish)'],
            'tune choice' => ['433 (i or ii) Grace'],
            'maybe about a person' => ['NIP Grace (maybe Naomi could talk us through singing this one?)'],
            'to be confirmed' => ['Grace (tbc, health depending)'],
        ];
    }

    #[Test]
    #[DataProvider('hedgedSelections')]
    public function the_recording_settles_a_hedged_selection_it_shows_in_place(string $line): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Bread', 'Grace']);
        $this->livestream($service, ['Opening', 'Grace']);
        $this->email($service, [['Opening', 'Opening'], ['Communion song: Bread', 'Bread'], [$line, 'Grace']]);

        $this->assertSame(0, $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->count());
    }

    #[Test]
    public function a_hedged_selection_the_recording_lacks_stays_open_without_being_refuted(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Middle', 'Grace']);
        $this->livestream($service, ['Opening', 'Bread']);
        $this->email($service, [['Opening', 'Opening'], ['Communion song: Middle', 'Middle'], ['Final hymn: Grace or Bread', 'Grace']]);

        $this->assertSame([], $this->refutedClaims($service));
        $mismatch = collect($this->pendingProposal($service)->conflicts)->firstWhere('kind', 'corroboration_mismatch');
        $this->assertStringContainsString('conditional', $mismatch['reason']);
    }

    #[Test]
    public function a_birthday_song_in_the_recording_is_not_part_of_the_planned_song_list(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Middle', 'Grace']);
        $this->ingest($service, ChurchServiceSource::Livestream, [
            ['position' => 1, 'type' => 'song', 'section_type' => 'song', 'title' => 'Happy Birthday', 'livestream_processing_id' => 'run-'.$service->id],
            ...array_map(fn (int $index, string $name): array => [
                'position' => $index + 2, 'type' => 'song', 'section_type' => 'song',
                'title' => $this->songs[$name]->title, 'song_id' => $this->songs[$name]->id,
                'livestream_processing_id' => 'run-'.$service->id,
            ], [0, 1, 2], ['Opening', 'Middle', 'Grace']),
        ], ChurchServiceEvidenceKind::Observed, ['format' => 'livestream-projection', 'version' => 1]);
        $this->email($service, [['Opening', 'Opening'], ['Middle', 'Middle'], ['Grace', 'Grace']]);

        $this->assertSame(0, $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->count());
    }

    #[Test]
    public function an_unidentified_recorded_song_that_is_not_a_birthday_song_still_counts(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Middle', 'Grace']);
        $this->ingest($service, ChurchServiceSource::Livestream, [
            ['position' => 1, 'type' => 'song', 'section_type' => 'song', 'title' => 'Unidentified singing', 'livestream_processing_id' => 'run-'.$service->id],
            ...array_map(fn (int $index, string $name): array => [
                'position' => $index + 2, 'type' => 'song', 'section_type' => 'song',
                'title' => $this->songs[$name]->title, 'song_id' => $this->songs[$name]->id,
                'livestream_processing_id' => 'run-'.$service->id,
            ], [0, 1, 2], ['Opening', 'Middle', 'Grace']),
        ], ChurchServiceEvidenceKind::Observed, ['format' => 'livestream-projection', 'version' => 1]);
        $this->email($service, [['Opening', 'Opening'], ['Middle', 'Middle'], ['Grace', 'Grace']]);

        $this->assertSame(1, $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->count());
    }

    /**
     * “Bless the Lord O my soul” is the exact title of one catalogue song and the first line of
     * another. The email resolver picks the exact title; the slides and recording show which was sung.
     *
     * @return array<string, array{list<string>, bool}>
     */
    public static function ambiguousNames(): array
    {
        return [
            'first song, beside one agreed neighbour' => [['Reasons', 'Opening', 'Grace'], true],
            'after a spontaneous song' => [['Opening', 'Reasons', 'Grace'], true],
            'the plan changed to another song' => [['Middle', 'Opening', 'Grace'], false],
        ];
    }

    /** @param list<string> $witnessed */
    #[Test]
    #[DataProvider('ambiguousNames')]
    public function a_bare_name_shared_by_two_catalogue_songs_takes_the_witnessed_one_in_its_slot(array $witnessed, bool $joins): void
    {
        $this->songs['Traditional'] = Song::factory()->create(['title' => 'Bless the Lord, O My Soul', 'alternate_title' => null, 'praise_number' => null]);
        $this->songs['Reasons'] = Song::factory()->create(['title' => 'Bless the Lord, O my soul (10000 reasons)', 'alternate_title' => 'Ten Thousand Reasons', 'praise_number' => null]);
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $plan = $witnessed === ['Opening', 'Reasons', 'Grace'] ? [['Opening', 'Opening'], ["NIP 'Bless the Lord O my soul'", 'Traditional'], ['Grace', 'Grace']] : [["NIP 'Bless the Lord O my soul'", 'Traditional'], ['Opening', 'Opening'], ['Grace', 'Grace']];

        $this->plan($service, ChurchServiceSource::OpenLp, $witnessed);
        $this->livestream($service, $witnessed);
        $this->email($service, $plan);

        $pending = $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->count();
        $this->assertSame($joins ? 0 : 1, $pending);
        if ($joins) {
            $this->assertNotContains("NIP 'Bless the Lord O my soul'", $service->fresh()->items()->pluck('title')->all());
        }
    }

    #[Test]
    public function a_numbered_selection_is_not_reread_as_another_song(): void
    {
        $this->songs['Traditional'] = Song::factory()->create(['title' => 'Bless the Lord, O My Soul', 'alternate_title' => null, 'praise_number' => null]);
        $this->songs['Reasons'] = Song::factory()->create(['title' => 'Bless the Lord, O my soul (10000 reasons)', 'alternate_title' => null, 'praise_number' => null]);
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Reasons', 'Opening', 'Grace']);
        $this->livestream($service, ['Reasons', 'Opening', 'Grace']);
        $this->email($service, [["123 'Bless the Lord O my soul'", 'Traditional'], ['Opening', 'Opening'], ['Grace', 'Grace']]);

        $this->assertSame(1, $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->count());
    }

    #[Test]
    public function a_livestream_that_did_not_end_with_the_final_hymn_asks_about_that_claim(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Grace']);
        $this->livestream($service, ['Grace', 'Opening']);
        $this->email($service, [['Final hymn: Grace', 'Grace']]);

        $refuted = $this->refutedClaims($service);
        $this->assertContains(['claim' => 'Final hymn: Grace', 'verdict' => 'not_last', 'witness' => 'livestream'], $refuted);
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: list<array{0: string, 1: ?string}>, 2: string}>
     */
    public static function heldSelections(): iterable
    {
        yield 'final hymn not last in the slides' => [['Grace', 'Opening'], [['Final hymn: Grace', 'Grace']], 'morning'];
        yield 'label names the other service' => [['Opening', 'Grace'], [['Final hymn for evening service: Grace', 'Grace']], 'morning'];
        yield 'unidentified final hymn' => [['Opening', 'Grace'], [['Final hymn: Something else', null]], 'morning'];
        yield 'position the slides cannot show' => [['Opening', 'Grace'], [['Hymn to follow sermon: Grace', 'Grace']], 'morning'];
        yield 'unlabelled subset' => [['Opening', 'Grace'], [['Opening', 'Opening']], 'morning'];
        yield 'choice still open' => [['Opening', 'Grace'], [["Final hymn: Grace (David's choice or Bread)", 'Grace']], 'morning'];
        yield 'attribution after alternatives' => [['Opening', 'Grace'], [['Final hymn: Grace or Bread (Naomi’s choice)', 'Grace']], 'morning'];
        yield 'attributed but unknown' => [['Opening', 'Grace'], [['Final hymn (Naomi’s choice)', null]], 'morning'];
        yield 'choice in the wrong position' => [['Grace', 'Opening'], [['Final hymn: Grace (Naomi’s choice)', 'Grace']], 'morning'];
        yield 'conditional choice' => [['Opening', 'Grace'], [['Final hymn: Grace or Bread', 'Grace']], 'morning'];
        yield 'final hymn repeated in the slides' => [['Grace', 'Opening', 'Grace'], [['Final hymn: Grace', 'Grace']], 'morning'];
        yield 'a song missing inside the run' => [['Opening', 'Middle', 'Grace'], [['Opening', 'Opening'], ['Final hymn: Grace', 'Grace']], 'morning'];
        yield 'communion hymn before the final hymn' => [['Opening', 'Bread', 'Grace'], [['Final hymn: Grace', 'Grace'], ['Communion hymn: Bread', 'Bread']], 'morning'];
    }

    /**
     * @param  list<string>  $slides
     * @param  list<array{0: string, 1: ?string}>  $email
     */
    #[Test]
    #[DataProvider('heldSelections')]
    public function selections_that_do_not_prove_their_claims_stage_for_review(array $slides, array $email, string $slot): void
    {
        $service = ChurchService::factory()->create(['service' => $slot]);

        $this->plan($service, ChurchServiceSource::OpenLp, $slides);
        $this->email($service, $email);

        $this->assertSame(1, $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->count());
        $this->assertTrue($service->fresh()->needs_review);
    }

    #[Test]
    #[DataProvider('uncertainClaims')]
    public function an_unconfirmed_plan_explains_the_outstanding_question_without_refuting_a_song(
        string $line, ?string $song, string $expected,
    ): void {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Grace']);
        $this->email($service, [[$line, $song]]);

        $mismatch = collect($this->pendingProposal($service)->conflicts)->firstWhere('kind', 'corroboration_mismatch');
        $this->assertSame([], $mismatch['refuted_claims']);
        $this->assertStringContainsString($expected, $mismatch['reason']);
        $this->assertStringNotContainsString('song_membership', $mismatch['reason']);
    }

    /** @return array<string, array{string, ?string, string}> */
    public static function uncertainClaims(): array
    {
        return [
            'extra slide' => ['Opening', 'Opening', 'OpenLP also lists ‘Grace Hymn’'],
            'credited song in an incomplete plan' => ['Opening (Ollie’s choice)', 'Opening', 'OpenLP also lists ‘Grace Hymn’'],
            'unidentified' => ['Final hymn: Something else', null, 'Could not identify ‘Final hymn: Something else’'],
            'conditional' => ['Final hymn: Grace or Bread', 'Grace', 'The email leaves ‘Final hymn: Grace or Bread’ conditional'],
            'other service' => ['Final hymn for evening service: Grace', 'Grace', 'names another service'],
            'position' => ['Hymn to follow sermon: Grace', 'Grace', 'cannot confirm the position'],
        ];
    }

    #[Test]
    public function only_the_source_with_an_extra_song_is_named_when_the_other_agrees(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Grace']);
        $this->livestream($service, ['Opening', 'Middle', 'Grace']);
        $this->email($service, [['Opening', 'Opening'], ['Grace', 'Grace']]);

        $mismatch = collect($this->pendingProposal($service)->conflicts)->firstWhere('kind', 'corroboration_mismatch');
        $this->assertSame([], $mismatch['refuted_claims']);
        $this->assertSame('The livestream also includes ‘Middle Hymn’. Check whether the email plan is complete.', $mismatch['reason']);
    }

    #[Test]
    public function a_single_unidentified_song_shows_the_comparison_without_merging_or_refuting_it(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Middle', 'Grace']);
        $this->livestream($service, ['Opening', 'Middle', 'Grace']);
        $this->email($service, [['Opening', 'Opening'], ['A different carol', null], ['Grace', 'Grace']]);

        $proposal = $this->pendingProposal($service);
        $mismatch = collect($proposal->conflicts)->firstWhere('kind', 'corroboration_mismatch');
        $this->assertSame([], $mismatch['refuted_claims']);
        $this->assertStringContainsString('Could not identify ‘A different carol’', $mismatch['reason']);
        $this->assertStringContainsString('OpenLP lists ‘Middle Hymn’ as song 2.', $mismatch['reason']);
        $this->assertStringContainsString('The livestream lists ‘Middle Hymn’ as song 2.', $mismatch['reason']);
        $this->assertCount(4, $proposal->proposed_items);
    }

    #[Test]
    public function multiple_unidentified_songs_do_not_suggest_a_positional_match(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Middle', 'Grace']);
        $this->email($service, [['A different carol', null], ['Another carol', null], ['Grace', 'Grace']]);

        $mismatch = collect($this->pendingProposal($service)->conflicts)->firstWhere('kind', 'corroboration_mismatch');
        $this->assertStringContainsString('Could not identify', $mismatch['reason']);
        $this->assertStringNotContainsString('as song', $mismatch['reason']);
    }

    #[Test]
    public function a_refuted_numbered_selection_shows_which_song_the_email_number_resolved_to(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $this->songs['Middle']->update(['canonical_key' => 'middle hymn 427', 'praise_number' => '427']);
        $this->songs['Grace']->update(['canonical_key' => 'grace hymn 479', 'praise_number' => '479']);
        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Grace']);
        $this->email($service, [['Opening', 'Opening'], ["427 'Grace Hymn'", 'Middle']]);

        $mismatch = collect($this->pendingProposal($service)->conflicts)->firstWhere('kind', 'corroboration_mismatch');
        $this->assertStringContainsString('The plan links #427 to ‘middle hymn’.', $mismatch['reason']);
        $this->assertStringContainsString('OpenLP lists ‘Grace Hymn #479’ as song 2.', $mismatch['reason']);
        $this->assertSame('absent', $mismatch['refuted_claims'][0]['verdict']);
    }

    #[Test]
    public function a_shortened_title_with_a_tune_request_needs_no_number_explanation(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $this->songs['Middle']->update(['canonical_key' => 'all for jesus all for jesus 836']);
        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Grace']);
        $this->email($service, [['Opening', 'Opening'], ["836 'All for Jesus' (well-known tune please)", 'Middle']]);

        $mismatch = collect($this->pendingProposal($service)->conflicts)->firstWhere('kind', 'corroboration_mismatch');
        $this->assertStringNotContainsString('The plan links', $mismatch['reason']);
    }

    #[Test]
    public function the_note_does_not_treat_a_verse_number_as_a_song_number(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $this->songs['Middle']->update(['canonical_key' => 'middle hymn 3']);
        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Grace']);
        $this->email($service, [['Opening', 'Opening'], ['Different title (verse 3)', 'Middle']]);

        $mismatch = collect($this->pendingProposal($service)->conflicts)->firstWhere('kind', 'corroboration_mismatch');
        $this->assertStringNotContainsString('The plan links', $mismatch['reason']);
    }

    #[Test]
    public function a_refuted_claim_is_named_in_the_review_question(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Middle']);
        $this->email($service, [['Opening', 'Opening'], ['Grace', 'Grace']]);

        $proposal = $this->pendingProposal($service);
        $mismatch = collect($proposal->conflicts)->firstWhere('kind', 'corroboration_mismatch');

        $this->assertSame([['claim' => 'Grace', 'verdict' => 'absent', 'witness' => 'openlp']], $mismatch['refuted_claims']);
        $this->assertStringContainsString('Grace', $mismatch['reason']);
        $this->assertStringContainsString('OpenLP lists ‘Middle Hymn’ as song 2.', $mismatch['reason']);
    }

    #[Test]
    public function one_source_refuting_a_song_does_not_hide_another_sources_extra_song(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Middle']);
        $this->livestream($service, ['Opening', 'Grace', 'Bread']);
        $this->email($service, [['Opening', 'Opening'], ['Grace', 'Grace']]);

        $mismatch = collect($this->pendingProposal($service)->conflicts)->firstWhere('dimension', 'song_membership');
        $this->assertStringContainsString('OpenLP lists ‘Middle Hymn’ as song 2.', $mismatch['reason']);
        $this->assertStringContainsString('The livestream also includes ‘Bread Hymn’.', $mismatch['reason']);
        $this->assertSame(['openlp'], array_column($mismatch['refuted_claims'], 'witness'));
    }

    #[Test]
    public function a_missing_song_in_a_shorter_witness_has_no_positional_comparison(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Grace']);
        $this->email($service, [['Opening', 'Opening'], ['Middle', 'Middle'], ['Grace', 'Grace']]);

        $mismatch = collect($this->pendingProposal($service)->conflicts)->firstWhere('kind', 'corroboration_mismatch');
        $this->assertStringContainsString('Middle', $mismatch['reason']);
        $this->assertStringNotContainsString('as song', $mismatch['reason']);
    }

    #[Test]
    public function a_refrain_cannot_override_a_numbered_song_or_another_catalogue_title(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $phrase = 'What a faithful God have I';
        $this->songs['Middle']->update(['lyrics_plain' => "{$phrase}\n{$phrase}", 'praise_number' => '150']);
        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Middle', 'Grace']);
        $this->email($service, [['Opening', 'Opening'], ["NIP '{$phrase}'", null], ['Grace', 'Grace']]);

        $projector = app(ChurchServiceProjector::class);
        $records = $service->sourceRecords()->with('assertions.sourceRecord')->get();
        $this->assertCount(4, $projector->project($records)->items);

        $this->songs['Middle']->update(['praise_number' => null]);
        $this->songs['Bread']->update(['alternate_title' => $phrase]);
        $this->assertCount(4, $projector->project($records)->items);
    }

    #[Test]
    #[DataProvider('refrainEvidence')]
    public function a_quoted_refrain_can_identify_only_the_unique_song_between_matching_neighbours(
        string $line, string $lyrics, ?string $otherLyrics, bool $matches,
    ): void {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $this->songs['Middle']->update(['lyrics_plain' => $lyrics]);
        if ($otherLyrics !== null) {
            $this->songs['Bread']->update(['lyrics_plain' => $otherLyrics]);
        }

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Middle', 'Grace']);
        $this->email($service, [['Opening', 'Opening'], [$line, null], ['Grace', 'Grace']]);

        if ($matches) {
            $this->assertApplied($service, ['Opening Hymn', 'Middle Hymn', 'Grace Hymn']);
            $projection = app(ChurchServiceProjector::class)->project($service->sourceRecords()->with('assertions.sourceRecord')->get());
            $this->assertContains('quoted_refrain', array_column($projection->fieldDecisions, 'match_method'));
        } else {
            $this->assertCount(4, $this->pendingProposal($service)->proposed_items);
        }
    }

    /** @return array<string, array{string, string, ?string, bool}> */
    public static function refrainEvidence(): array
    {
        $phrase = 'What a faithful God have I';
        $line = "NIP '{$phrase}'";
        $lyrics = "Verse one\n{$phrase}!\nVerse two\n{$phrase}";

        return [
            'unique repeated line' => [$line, $lyrics, null, true],
            'curly quotes' => ["NIP ‘{$phrase}’", $lyrics, null, true],
            'line sung once' => [$line, $phrase, null, false],
            'other song shares the line' => [$line, $lyrics, $phrase, false],
            'only part of a line' => [$line, "{$phrase} today\n{$phrase} today", null, false],
            'short phrase' => ["NIP 'Jesus is Lord'", "Jesus is Lord\nJesus is Lord", null, false],
            'alternative' => ["{$line} or another song", $lyrics, null, false],
            'numbered instruction' => ["#123 '{$phrase}'", $lyrics, null, false],
        ];
    }

    #[Test]
    public function an_unidentified_song_with_a_compatible_title_takes_the_slide_in_its_slot(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $fount = Song::factory()->create(['title' => 'Come O Fount Of Every Blessing', 'alternate_title' => null, 'praise_number' => null]);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', $fount, 'Grace']);
        $this->email($service, [['Opening', 'Opening'], ["NIP 'Come of fount of every blessing' (modern version)", null], ['Grace', 'Grace']]);

        $this->assertApplied($service, ['Opening Hymn', 'Come O Fount Of Every Blessing', 'Grace Hymn']);
        $this->assertSame($fount->id, $service->items()->where('position', 2)->value('song_id'));
    }

    #[Test]
    #[DataProvider('endTitles')]
    public function an_unlabelled_end_requires_a_close_title_and_the_rest_of_the_song_list(
        string $line, string $title, bool $first, bool $joins,
    ): void {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $song = Song::factory()->create(['title' => $title, 'alternate_title' => null, 'praise_number' => null]);
        $plan = ['Opening', 'Middle', $song];
        $claims = [['Opening', 'Opening'], ['Middle', 'Middle'], [$line, null]];
        $this->plan($service, ChurchServiceSource::OpenLp, $first ? array_reverse($plan) : $plan);
        $this->email($service, $first ? array_reverse($claims) : $claims, positionOffset: 2);

        if (! $joins) {
            $this->assertNotNull($this->pendingProposal($service));

            return;
        }

        $titles = ['Opening Hymn', 'Middle Hymn', $title];
        $this->assertApplied($service, $first ? array_reverse($titles) : $titles);
    }

    /** @return array<string, array{string, string, bool, bool}> */
    public static function endTitles(): array
    {
        return [
            'spelling' => ["Song NIP 'May the grace of Christ, our Savior'", 'May the grace of Christ, our Saviour', false, true],
            'typo' => ["NIP 'Come O found of every blessing'", 'Come O Fount Of Every Blessing (plus extra verse)', true, true],
            'placeholder' => ['Hymn (Peter)', 'O I Have Heard The Gospel Told', false, false],
            'shared opening' => ['NIP Jesus is Lord', 'Jesus Is Lord the cry that echoes through creation', true, false],
            'different ending' => ['Guide me O thou great Jehovah', 'Guide Me O My Great Redeemer', false, false],
            'different number' => ['May the grace of Christ our Savior #501', 'May the grace of Christ our Saviour #502', true, false],
            'conditional' => ['Maybe May the grace of Christ our Savior', 'May the grace of Christ our Saviour', false, false],
        ];
    }

    #[Test]
    public function a_mistyped_number_does_not_split_two_assertions_with_the_same_catalogue_identity(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $this->songs['Grace']->update(['title' => 'Grace Hymn #1160']);
        $this->plan($service, ChurchServiceSource::OpenLp, ['Grace']);
        $this->email($service, [['Grace Hymn #1190', 'Grace']]);

        $this->assertApplied($service, ['Grace Hymn #1160']);
    }

    #[Test]
    public function equal_positions_cannot_override_conflicting_hymn_numbers(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $song = Song::factory()->create(['title' => 'May the grace of Christ our Saviour #502', 'praise_number' => '502']);
        $this->plan($service, ChurchServiceSource::OpenLp, [$song]);
        $this->email($service, [['May the grace of Christ our Savior #501', null]]);

        $this->assertCount(2, $this->pendingProposal($service)->proposed_items);
    }

    #[Test]
    public function a_similar_end_title_cannot_fill_a_shorter_plan(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $song = Song::factory()->create(['title' => 'May the grace of Christ our Saviour']);
        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Middle', 'Grace', $song]);
        $this->email($service, [['Middle', 'Middle'], ['Grace', 'Grace'], ['May the grace of Christ our Savior', null]]);
        $this->assertNotNull($this->pendingProposal($service));
    }

    #[Test]
    public function a_placeholder_takes_the_slide_in_its_slot(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Middle', 'Grace']);
        $this->email($service, [['Opening', 'Opening'], ['Song - still to be chosen', null], ['Grace', 'Grace']]);

        $this->assertApplied($service, ['Opening Hymn', 'Middle Hymn', 'Grace Hymn']);
    }

    #[Test]
    public function a_matching_praise_number_takes_the_slide_in_its_slot(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $sorrows = Song::factory()->create(['title' => 'Man Of Sorrows #433', 'alternate_title' => null, 'praise_number' => '433']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', $sorrows, 'Grace']);
        $this->email($service, [['Opening', 'Opening'], ['- 433i', null], ['Grace', 'Grace']]);

        $this->assertApplied($service, ['Opening Hymn', 'Man Of Sorrows #433', 'Grace Hymn']);
    }

    #[Test]
    public function a_contradicting_title_does_not_take_the_slide(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $joy = Song::factory()->create(['title' => 'Jesus Joy Of The Highest Heaven', 'alternate_title' => null, 'praise_number' => null]);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', $joy, 'Grace']);
        $this->email($service, [['Opening', 'Opening'], ["NIP 'Mary, did you know'", null], ['Grace', 'Grace']]);

        $this->assertNotNull($this->pendingProposal($service));
    }

    #[Test]
    public function a_slot_is_not_filled_when_a_witness_puts_another_song_there(): void
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);

        $this->plan($service, ChurchServiceSource::OpenLp, ['Opening', 'Middle', 'Grace']);
        $this->livestream($service, ['Opening', 'Bread', 'Grace']);
        $this->email($service, [['Opening', 'Opening'], ['Song: to be chosen', null], ['Grace', 'Grace']]);

        $this->assertNotNull($this->pendingProposal($service));
    }

    /** @param list<string> $titles */
    private function assertApplied(ChurchService $service, array $titles): void
    {
        $service->refresh();
        $this->assertSame(
            [],
            $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->pluck('conflicts')->all(),
        );
        $this->assertSame($titles, $service->items()->orderBy('position')->pluck('title')->all());
    }

    private function pendingProposal(ChurchService $service): ChurchServiceMergeProposal
    {
        return $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->latest('id')->firstOrFail();
    }

    /** @return list<array<string, string>> */
    private function refutedClaims(ChurchService $service): array
    {
        return collect($this->pendingProposal($service)->conflicts)
            ->where('kind', 'corroboration_mismatch')
            ->flatMap(fn (array $conflict): array => $conflict['refuted_claims'] ?? [])
            ->values()
            ->all();
    }

    /** @param list<string|Song> $songs */
    private function plan(ChurchService $service, ChurchServiceSource $source, array $songs): void
    {
        $items = [];
        foreach ($songs as $index => $song) {
            $song = is_string($song) ? $this->songs[$song] : $song;
            $items[] = ['position' => $index + 1, 'type' => 'song', 'title' => $song->title, 'song_id' => $song->id];
        }

        $this->ingest($service, $source, $items, ChurchServiceEvidenceKind::Planned, ['format' => 'test', 'version' => 1]);
    }

    /** @param list<string> $songs */
    private function livestream(ChurchService $service, array $songs, ?string $sourceKey = null): void
    {
        $items = [];
        foreach ($songs as $index => $name) {
            $items[] = [
                'position' => $index + 1,
                'type' => 'song',
                'section_type' => 'song',
                'title' => $this->songs[$name]->title,
                'song_id' => $this->songs[$name]->id,
                'livestream_processing_id' => 'run-'.$service->id,
            ];
        }

        $this->ingest($service, ChurchServiceSource::Livestream, $items, ChurchServiceEvidenceKind::Observed, ['format' => 'livestream-projection', 'version' => 1], $sourceKey);
    }

    /** @param list<array{0: string, 1: ?string, 2?: string}> $claims  The email line, the song it resolved to, and its type if not a song. */
    private function email(ChurchService $service, array $claims, int $positionOffset = 0): void
    {
        $items = [];
        foreach ($claims as $index => $claim) {
            [$line, $song] = $claim;
            $type = $claim[2] ?? 'song';
            $items[] = [
                'position' => $index + 1 + $positionOffset,
                'type' => $type,
                'section_type' => match ($type) {
                    'song' => 'song',
                    'prayer' => 'prayer',
                    default => 'other',
                },
                'title' => $line,
                'source_title' => $line,
                'song_id' => $song === null ? null : $this->songs[$song]->id,
            ];
        }

        $this->ingest($service, ChurchServiceSource::Email, $items, ChurchServiceEvidenceKind::Planned, [
            'format' => 'email-plan',
            'version' => 2,
            'unattended_content_finalization' => false,
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $fingerprint
     */
    private function ingest(ChurchService $service, ChurchServiceSource $source, array $items, ChurchServiceEvidenceKind $kind, array $fingerprint, ?string $sourceKey = null): void
    {
        app(IngestChurchServiceSourceRevision::class)->execute(
            $service,
            new ChurchServiceSourceRevision(
                source: $source,
                sourceKey: $sourceKey ?? "{$source->value}-{$service->getKey()}",
                inputHash: CanonicalJson::hash($items),
                assertions: app(ChurchServiceAssertionNormalizer::class)->normalize($items, $kind),
                processingFingerprint: $fingerprint,
            ),
        );
    }
}
