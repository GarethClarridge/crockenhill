<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Livewire\Admin\Users\EditUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PasswordChangeLogsOutTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function changing_a_password_ends_sessions_that_are_already_open(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('members.home'))->assertOk();
        $this->get(route('members.home'))->assertOk();

        $user->password = Hash::make('A-new-passw0rd!');
        $user->save();

        $this->actingAs($user->fresh())->get(route('members.home'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    #[Test]
    public function changing_a_password_ends_logins_kept_by_remember_me(): void
    {
        $user = User::factory()->create(['remember_token' => 'remembered']);
        $guard = Auth::guard('web');
        $cookie = fn (): string => $user->id.'|remembered|'.$guard->hashPasswordForCookie($user->password);
        $old = $cookie();

        $this->withCookie($guard->getRecallerName(), $old)->get(route('members.home'))->assertOk();

        $user->password = Hash::make('A-new-passw0rd!');
        $user->save();
        $this->flushSession();
        Auth::forgetGuards();

        $this->withCookie($guard->getRecallerName(), $old)->get(route('members.home'))->assertRedirect(route('login'));
    }

    #[Test]
    public function an_admin_who_changes_their_own_password_here_stays_logged_in(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get(route('admin.users.edit', $admin))->assertOk()
            ->assertSee('Changing it logs them out everywhere');

        Livewire::test(EditUser::class, ['user' => $admin->fresh()])
            ->set('changePassword', true)
            ->set('password', 'C0mplex_Passw0rd!')
            ->set('passwordConfirmation', 'C0mplex_Passw0rd!')
            ->call('save')
            ->assertHasNoErrors();

        // The session is checked against this account's password, so it must be the new one.
        $this->assertTrue(Hash::check('C0mplex_Passw0rd!', Auth::user()->getAuthPassword()));
    }
}
