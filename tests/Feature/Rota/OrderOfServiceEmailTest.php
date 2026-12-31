<?php

declare(strict_types=1);

namespace Tests\Feature\Rota;

use App\Data\PlannedServiceItem;
use App\Enums\RotaRole;
use App\Enums\ServiceSectionType;
use App\Models\Preacher;
use App\Models\RotaServiceOrder;
use App\Models\RotaServicePlan;
use App\Models\Song;
use App\Presenters\OrderOfServiceEmailPresenter;
use App\Services\Song\SongTitleResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The order-of-service email made from a plan (#1587).
 */
class OrderOfServiceEmailTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_says_everything_in_the_plan_and_on_the_rota(): void
    {
        $grace = Song::factory()->create(['title' => 'Amazing Grace #0772', 'canonical_key' => 'amazing grace 772', 'praise_number' => '0772']);
        $alone = Song::factory()->create(['title' => 'In Christ Alone', 'canonical_key' => 'in christ alone', 'praise_number' => null]);
        $plan = $this->morning([
            'preacher_id' => Preacher::factory()->create(['name' => 'Pat Preacher'])->id,
            'sermon_series' => 'John',
            'sermon_title' => 'God so loved',
            'passage' => 'John 3:16-21',
            'childrens_talk_speaker' => 'Tess Talk',
            'childrens_talk_series' => 'Parables',
            'childrens_talk_subject' => 'The lost sheep',
            'mission_speaker' => 'Mo Mission',
            'mission_partner' => 'Bible Society',
            'communion' => true,
            'communion_leader' => 'Lou Table',
            'communion_distribution' => 'Ann and Bob',
        ]);
        $body = $this->body($plan, [
            PlannedServiceItem::typed(ServiceSectionType::Welcome),
            PlannedServiceItem::typed(ServiceSectionType::Song, $grace->title, $grace->id),
            PlannedServiceItem::typed(ServiceSectionType::Prayer, 'for the nations'),
            PlannedServiceItem::fromRota(RotaRole::ChildrensTalk),
            PlannedServiceItem::typed(ServiceSectionType::Song, $alone->title, $alone->id),
            PlannedServiceItem::fromRota(RotaRole::Mission),
            PlannedServiceItem::typed(ServiceSectionType::BibleReading, 'Psalm 23'),
            PlannedServiceItem::fromRota(RotaRole::Reader),
            PlannedServiceItem::typed(ServiceSectionType::Song, 'A brand new song'),
            PlannedServiceItem::fromRota(RotaRole::Preacher),
            PlannedServiceItem::typed(ServiceSectionType::Other, 'Baptism of Sam'),
            PlannedServiceItem::fromRota(RotaRole::CommunionLeader),
            PlannedServiceItem::typed(ServiceSectionType::Song),
        ], ['He loved', ['point' => 'He gave', 'sub_points' => ['his Son', 'for us']]]);

        $this->assertSame(<<<'TEXT'
            Morning service, Sunday 3 January 2027

            Leader: Lee Leader
            Preacher: Pat Preacher

            Welcome
            Song: Praise! 772 Amazing Grace
            Prayer: for the nations
            Children’s talk: Parables · The lost sheep, Tess Talk
            Song: In Christ Alone
            Mission: Bible Society, Mo Mission
            Bible reading: Psalm 23
            Bible reading: John 3:16-21, read by Lee Leader
            Song: A brand new song
            Sermon: John · God so loved, John 3:16-21
               1. He loved
               2. He gave
                  - his Son
                  - for us
            Baptism of Sam
            Communion: led by Lou Table; distributed by Ann and Bob
            Song: to be chosen
            TEXT, $body);
    }

    #[Test]
    public function it_follows_the_rota_and_names_nobody_who_needs_cover(): void
    {
        $plan = $this->morning(['preacher_name' => 'Pat Preacher', 'childrens_talk_speaker' => 'Tess Talk', 'mission_speaker' => 'Mo Mission', 'communion' => true]);
        $items = array_values(array_filter(array_map(PlannedServiceItem::fromRota(...), PlannedServiceItem::ROTA_ROLES)));
        $this->assertStringContainsString("Children’s talk: Tess Talk\nMission: Mo Mission\nBible reading: to be confirmed, read by Lee Leader\nSermon\nCommunion", $this->body($plan, $items));

        $plan->update([
            'leader' => 'Nia New',
            'passage' => 'John 1',
            'has_mission_slot' => false,
            'communion' => false,
            'needs_cover' => ['preacher', 'childrens_talk'],
        ]);
        $body = $this->body($plan, $items);

        $this->assertStringContainsString("Leader: Nia New\nPreacher: to be confirmed\n\nChildren’s talk: to be confirmed\nBible reading: John 1, read by Nia New\nSermon: John 1", $body);
        foreach (['Pat Preacher', 'Tess Talk', 'Mo Mission', 'Mission', 'Communion'] as $gone) {
            $this->assertStringNotContainsString($gone, $body);
        }
    }

    #[Test]
    public function an_evening_has_its_prayer_topics(): void
    {
        $plan = RotaServicePlan::factory()->on('2027-01-03')->evening()->create(['prayer_topics' => 'Our schools']);

        $this->assertStringContainsString("Evening service, Sunday 3 January 2027\n\nLeader: to be confirmed\nPreacher: to be confirmed\nPrayer topics: Our schools\n", $this->body($plan, []));
    }

    #[Test]
    public function there_is_no_email_without_a_saved_plan_or_a_service_here(): void
    {
        $plan = $this->morning([]);
        $emails = app(OrderOfServiceEmailPresenter::class);

        $this->assertNull($emails->email(RotaServiceOrder::forPlan($plan)));
        RotaServiceOrder::factory()->for($plan, 'plan')->create();
        $this->assertSame('Order of service: Sunday 3 January 2027, morning', $emails->email(RotaServiceOrder::forPlan($plan))?->subject);
        $plan->update(['not_held_here' => true]);
        $this->assertNull($emails->email(RotaServiceOrder::forPlan($plan)));
    }

    /** So an email that is copied out and comes back in by the inbox finds the same song. */
    #[Test]
    #[DataProvider('songs')]
    public function the_importer_can_read_a_song_line_back(string $title, ?string $number, string $name): void
    {
        $song = Song::factory()->create(['title' => $title, 'canonical_key' => $title, 'praise_number' => $number]);
        Song::factory()->create(['title' => 'Something Else #7', 'canonical_key' => 'something else 7', 'praise_number' => '7']);

        $this->assertSame($name, $song->nameWithPraiseNumber());
        $this->assertSame($song->id, SongTitleResolver::fromDatabase()->resolve("Song: {$name}")?->songId);
    }

    /** @return iterable<string, array{string, string|null, string}> */
    public static function songs(): iterable
    {
        yield 'number in the title' => ['Amazing Grace #772', '772', 'Praise! 772 Amazing Grace'];
        yield 'padded number with a letter' => ['Give To Our God #046A', '046A', 'Praise! 46a Give To Our God'];
        yield 'number only in its own column' => ['O Sing A New Song', '96', 'Praise! 96 O Sing A New Song'];
        yield 'number only in the title' => ['Meekness And Majesty #315', null, 'Praise! 315 Meekness And Majesty'];
        yield 'not in Praise!' => ['Oceans Of Mercy', null, 'Oceans Of Mercy'];
    }

    /** @param  array<string, mixed>  $attributes */
    private function morning(array $attributes): RotaServicePlan
    {
        return RotaServicePlan::factory()->on('2027-01-03')->create(['leader' => 'Lee Leader', ...$attributes]);
    }

    /**
     * @param  list<PlannedServiceItem>  $items
     * @param  list<string|array{point: string, sub_points: list<string>}>|null  $points
     */
    private function body(RotaServicePlan $plan, array $items, ?array $points = null): string
    {
        RotaServiceOrder::query()->whereBelongsTo($plan, 'plan')->delete();
        RotaServiceOrder::factory()->for($plan, 'plan')->create(['items' => $items, 'sermon_points' => $points]);

        return app(OrderOfServiceEmailPresenter::class)->email(RotaServiceOrder::forPlan($plan->refresh()))->body ?? '';
    }
}
