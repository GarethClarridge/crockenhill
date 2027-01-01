<?php

declare(strict_types=1);

namespace Tests\Browser\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

class MembersLoginTest extends DuskTestCase
{
    use DatabaseTruncation;

    public function test_a_member_can_log_in_and_out_from_the_menu(): void
    {
        $user = User::factory()->create(['password' => bcrypt('password')]);

        $this->browse(function (Browser $browser) use ($user): void {
            $browser->logout()
                ->visit('/christ')
                ->click('button[aria-controls="mobile-menu"]')
                ->waitFor('#mobile-menu a[href$="/login"]')
                ->click('#mobile-menu a[href$="/login"]')
                ->waitForLocation('/login')
                ->assertSee('This is for church members')
                ->type('#email', $user->email)
                ->type('#password', 'password')
                ->press('Log in')
                ->waitForLocation('/church/members')
                ->assertSee('Past services')
                ->click('button[aria-controls="mobile-menu"]')
                ->waitFor('#mobile-menu form button')
                ->click('#mobile-menu form button')
                ->waitForLocation('/')
                ->assertGuest();
        });
    }
}
