<?php

declare(strict_types=1);

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HomeNoEveningServiceNoticeTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function home_page_says_there_is_no_evening_service_on_27_december(): void
    {
        foreach (['2026-12-27 00:00', '2026-12-27 23:59'] as $time) {
            $this->travelTo(CarbonImmutable::parse($time, 'Europe/London'));

            $this->get(route('home'))
                ->assertOk()
                ->assertSee('No evening service tonight')
                ->assertSee('There is no 6:00pm service today, Sunday 27 December.');
        }
    }

    #[Test]
    public function home_page_hides_the_notice_on_any_other_day(): void
    {
        foreach (['2026-12-26 23:59', '2026-12-28 00:00'] as $time) {
            $this->travelTo(CarbonImmutable::parse($time, 'Europe/London'));

            $this->get(route('home'))
                ->assertOk()
                ->assertDontSee('No evening service tonight');
        }
    }
}
