<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Admin\Members;

use App\Enums\MemberEmailSource;
use App\Livewire\Admin\Members\ManageMemberList;
use App\Livewire\Admin\Users\CreateUser;
use App\Livewire\Admin\Users\EditUser;
use App\Models\MemberEmail;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ManageMemberListTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config(['church.members.list_required' => true]);
        $this->admin = User::factory()->crockenhillAdmin()->create(['name' => 'The Admin', 'email' => 'admin@example.com']);
        MemberEmail::factory()->approved()->create(['email' => 'admin@example.com']);
        $this->actingAs($this->admin);
    }

    #[Test]
    public function a_pasted_column_is_checked_first_and_saved_only_when_approved(): void
    {
        User::factory()->create(['name' => 'Ann Account', 'email' => 'ann@example.com']);

        $page = $this->check("Email address\n  Ann@Example.com \n\n\"bob@example.com\"\r\n\u{FEFF}cat@example.com,")
            ->assertSee('To add: 3')
            ->assertSee('Ann Account has an account');
        $this->assertSame(['admin@example.com'], $this->listed());

        $page->call('approveChanges')->assertHasNoErrors()->assertSet('pasted', '');

        $this->assertSame(['admin@example.com', 'ann@example.com', 'bob@example.com', 'cat@example.com'], $this->listed());
        $this->assertSame($this->admin->id, MemberEmail::query()->where('email', 'bob@example.com')->value('added_by_user_id'));
    }

    #[Test]
    public function a_later_copy_removes_people_only_after_a_second_tick(): void
    {
        foreach (['ann', 'bob'] as $name) {
            MemberEmail::factory()->create(['email' => "{$name}@example.com"]);
        }
        $bob = User::factory()->crockenhillAdmin()->create(['name' => 'Bob Leaver', 'email' => 'bob@example.com']);
        $this->assertTrue($bob->canAccessAdmin());

        $page = $this->check('ann@example.com')
            ->assertSee('To remove: 1')
            ->assertSee('Is this the whole list?')
            ->assertSee('Bob Leaver will lose access and stop being an admin');

        $page->call('approveChanges')->assertHasErrors('confirmRemovals');
        $this->assertContains('bob@example.com', $this->listed());

        $page->set('confirmRemovals', true)->call('approveChanges')->assertHasNoErrors();

        $this->assertSame(['admin@example.com', 'ann@example.com'], $this->listed());
        $this->assertFalse($bob->refresh()->canAccessMembersArea());
        $this->assertFalse($bob->is_admin, 'Listing the address again must not make the account an admin again.');
    }

    #[Test]
    public function an_empty_or_broken_copy_changes_nothing(): void
    {
        MemberEmail::factory()->create(['email' => 'ann@example.com']);

        $this->check('   ')->assertHasErrors('pasted');

        foreach (["Email\n\n", "bob@example.com\nBob Smith\n01322 000000"] as $pasted) {
            $this->check($pasted)
                ->assertSee('This cannot be used')
                ->set('confirmRemovals', true)
                ->call('approveChanges')
                ->assertDispatched('notify', type: 'error');
        }

        $this->assertSame(['admin@example.com', 'ann@example.com'], $this->listed());
    }

    #[Test]
    public function an_address_listed_twice_is_added_only_when_ticked(): void
    {
        $pasted = "family@example.com\nFAMILY@example.com\nann@example.com";

        $this->check($pasted)
            ->assertSee('These addresses are in the list more than once')
            ->assertSee('To add: 1')
            ->call('approveChanges');
        $this->assertSame(['admin@example.com', 'ann@example.com'], $this->listed());

        $this->check($pasted)
            ->set('confirmedShared', ['family@example.com'])
            ->assertSee('To add: 1')
            ->call('approveChanges');
        $this->assertSame(['admin@example.com', 'ann@example.com', 'family@example.com'], $this->listed());

        $this->check($pasted)->assertSee("The members' list already matches", false);
    }

    #[Test]
    public function approving_is_refused_when_the_list_changed_after_the_check(): void
    {
        $page = $this->check('ann@example.com');
        MemberEmail::factory()->create(['email' => 'late@example.com']);

        $page->set('confirmRemovals', true);
        $page->assertSee('To remove: 1')->assertSet('confirmRemovals', false);

        MemberEmail::factory()->create(['email' => 'later@example.com']);
        $page->call('approveChanges')->assertHasErrors('confirmRemovals');

        $this->assertNotContains('ann@example.com', $this->listed());
    }

    #[Test]
    public function additions_shown_before_another_change_are_not_saved(): void
    {
        $page = $this->check("ann@example.com\nbob@example.com");
        MemberEmail::factory()->create(['email' => 'bob@example.com']);

        $page->call('approveChanges')->assertDispatched('notify', type: 'error');

        $this->assertSame(['admin@example.com', 'bob@example.com'], $this->listed());
    }

    #[Test]
    public function an_update_leaves_separately_approved_addresses_alone_until_the_contact_list_has_them(): void
    {
        MemberEmail::factory()->approved()->create(['email' => 'second@example.com']);

        $this->check('ann@example.com')->call('approveChanges');
        $this->assertContains('second@example.com', $this->listed());

        $this->check("ann@example.com\nsecond@example.com")->call('approveChanges');
        $this->assertSame(MemberEmailSource::ContactList, MemberEmail::query()->where('email', 'second@example.com')->firstOrFail()->source);

        $this->check('ann@example.com')->assertSee('To remove: 1');
    }

    #[Test]
    public function nobody_can_take_their_own_address_off_the_list(): void
    {
        $own = MemberEmail::query()->where('email', 'admin@example.com')->firstOrFail();
        $own->update(['source' => MemberEmailSource::ContactList]);

        $this->check('ann@example.com')->set('confirmRemovals', true)->call('approveChanges')
            ->assertDispatched('notify', type: 'error');
        Livewire::test(ManageMemberList::class)->call('removeEmail', $own)->assertDispatched('notify', type: 'error');

        $this->assertSame(['admin@example.com'], $this->listed());
        $this->assertTrue($this->admin->refresh()->canAccessAdmin());
    }

    #[Test]
    public function an_account_waiting_for_approval_can_be_approved_and_removed(): void
    {
        User::factory()->create(['name' => 'Quiet Account']);
        $user = User::factory()->create(['name' => 'Waiting Person', 'member_approval_requested_at' => now()]);
        $this->get(route('members.home'))->assertSee('waiting for approval');

        $page = Livewire::test(ManageMemberList::class)
            ->assertSeeInOrder(['Waiting Person', 'Asked on', 'Quiet Account'])
            ->call('approveAccount', $user);

        $this->assertTrue($user->refresh()->canAccessMembersArea());
        $this->assertNull($user->member_approval_requested_at);

        $page->call('removeEmail', MemberEmail::query()->where('email', $user->email)->firstOrFail());
        $this->assertFalse($user->canAccessMembersArea());
    }

    #[Test]
    public function one_address_can_be_added_by_hand(): void
    {
        Livewire::test(ManageMemberList::class)
            ->set('newEmail', 'not an address')->call('addEmail')->assertHasErrors('newEmail')
            ->set('newEmail', ' New@Example.com ')->call('addEmail')->assertHasNoErrors()
            ->set('newEmail', 'new@example.com')->call('addEmail')->assertHasNoErrors();

        $this->assertSame(['admin@example.com', 'new@example.com'], $this->listed());
    }

    #[Test]
    public function before_the_list_is_in_use_the_page_says_who_would_lose_access(): void
    {
        config(['church.members.list_required' => false]);
        MemberEmail::query()->delete();
        $uploader = User::factory()->crockenhillAdmin()->create(['name' => 'Church Computer']);
        $uploader->createToken('Uploader');

        Livewire::test(ManageMemberList::class)
            ->assertSee('Accounts that would lose access')
            ->assertSee('Your own address is not on the list')
            ->assertSee('Church Computer')
            ->assertSee('Used by another program to upload');
    }

    #[Test]
    public function only_somebody_on_the_list_can_be_made_an_admin(): void
    {
        $user = User::factory()->create();

        Livewire::test(ManageMemberList::class)->call('setAdmin', $user->email, true)->assertDispatched('notify', type: 'error');
        Livewire::test(EditUser::class, ['user' => $user])->set('isAdmin', true)->call('save')->assertHasErrors('isAdmin');
        Livewire::test(CreateUser::class)
            ->set('name', 'New Admin')->set('email', 'new-admin@example.com')
            ->set('password', 'StrongPass123!@#Unique')->set('passwordConfirmation', 'StrongPass123!@#Unique')
            ->set('isAdmin', true)->call('save')->assertHasErrors('isAdmin');
        $this->assertFalse($user->refresh()->is_admin);

        MemberEmail::factory()->create(['email' => $user->email]);
        Livewire::test(ManageMemberList::class)->call('setAdmin', $user->email, true);
        $this->assertTrue($user->refresh()->is_admin);
    }

    #[Test]
    public function somebody_can_be_made_an_admin_before_they_sign_up(): void
    {
        Livewire::test(ManageMemberList::class)
            ->set('newEmail', 'Early@Example.com')->set('newIsAdmin', true)->call('addEmail')->assertHasNoErrors()
            ->assertSet('newIsAdmin', false)
            ->assertSee('Admin once they confirm their address');

        $user = User::factory()->create(['email' => 'early@example.com', 'email_verified_at' => null]);
        $this->assertFalse($user->is_admin, 'Signing up is not enough: anybody can type this address.');

        $link = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1($user->email)]);
        $this->actingAs($user)->get($link)->assertRedirect();
        $this->assertTrue($user->refresh()->canAccessAdmin());

        // The decision is used up, so confirming again cannot undo a later one.
        $this->actingAs($this->admin);
        Livewire::test(ManageMemberList::class)->call('setAdmin', $user->email, false);
        $user->refresh()->forceFill(['email_verified_at' => null])->save();
        $this->actingAs($user)->get($link)->assertRedirect();
        $this->assertFalse($user->refresh()->is_admin);
    }

    #[Test]
    public function an_advance_admin_can_be_taken_back_or_dropped_with_the_address(): void
    {
        $entry = MemberEmail::factory()->create(['email' => 'early@example.com']);
        $page = Livewire::test(ManageMemberList::class)->call('setAdmin', 'early@example.com', true);
        $this->assertTrue($entry->refresh()->make_admin);

        $page->call('setAdmin', 'early@example.com', false);
        $this->assertFalse($entry->refresh()->make_admin);

        $page->call('setAdmin', 'early@example.com', true)->call('removeEmail', $entry)->call('approveAccount', $this->admin);
        $page->set('newEmail', 'early@example.com')->call('addEmail');
        $user = User::factory()->create(['email' => 'early@example.com']);
        event(new Verified($user));
        $this->assertFalse($user->refresh()->is_admin);

        $page->call('setAdmin', 'stranger@example.com', true)->assertDispatched('notify', type: 'error');
    }

    #[Test]
    public function an_advance_admin_is_read_under_the_lock_that_grants_it(): void
    {
        MemberEmail::factory()->create(['email' => 'early@example.com', 'make_admin' => true]);
        $user = User::factory()->create(['email' => 'early@example.com']);
        DB::enableQueryLog();

        event(new Verified($user));

        $reads = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, 'from `member_emails`'));
        $this->assertTrue($user->refresh()->is_admin);
        $this->assertNotEmpty($reads);
        $this->assertSame([], $reads->reject(fn (string $sql): bool => str_ends_with($sql, 'for update'))->values()->all(), 'An unlocked read could restore admin rights that were just taken back.');
    }

    #[Test]
    public function the_account_form_shows_and_settles_an_advance_admin(): void
    {
        Notification::fake();
        $entry = MemberEmail::factory()->create(['email' => 'early@example.com', 'make_admin' => true]);
        $user = User::factory()->create(['email' => 'early@example.com', 'email_verified_at' => null]);

        Livewire::test(EditUser::class, ['user' => $user])->assertSet('isAdmin', true)
            ->set('isAdmin', false)->call('save')->assertHasNoErrors();
        $this->assertFalse($entry->refresh()->make_admin);
        $user->refresh()->markEmailAsVerified();
        event(new Verified($user));
        $this->assertFalse($user->refresh()->is_admin);

        $entry->update(['make_admin' => true]);
        Livewire::test(EditUser::class, ['user' => $user])->set('email', 'moved@example.com')->set('isAdmin', false)->call('save')->assertHasNoErrors();
        $this->assertFalse($entry->refresh()->make_admin, 'The old address must not keep the decision.');
    }

    #[Test]
    public function an_account_created_already_confirmed_keeps_an_advance_decision(): void
    {
        MemberEmail::factory()->create(['email' => 'early@example.com', 'make_admin' => true]);

        Livewire::test(CreateUser::class)
            ->set('name', 'Early Admin')->set('email', 'early@example.com')
            ->set('password', 'StrongPass123!@#Unique')->set('passwordConfirmation', 'StrongPass123!@#Unique')
            ->set('sendVerification', false)->call('save')->assertHasNoErrors();

        $this->assertTrue(User::query()->where('email', 'early@example.com')->firstOrFail()->canAccessAdmin());
    }

    #[Test]
    public function everybody_is_in_one_list_that_can_be_searched_and_narrowed(): void
    {
        MemberEmail::factory()->create(['email' => 'later@example.com']);
        User::factory()->create(['name' => 'Under_score', 'email' => 'guest@example.com', 'email_verified_at' => null]);

        $shown = fn (string $search, string $group): array => array_column(
            Livewire::withQueryParams(['search' => $search, 'group' => $group])->test(ManageMemberList::class)->viewData('people'),
            'email',
        );

        $this->assertSame(['later@example.com', 'admin@example.com', 'guest@example.com'], $shown('', ''));
        $this->assertSame(['admin@example.com'], $shown('THE admin', ''));
        $this->assertSame(['guest@example.com'], $shown('_', ''));
        $this->assertSame([], $shown('%', ''));
        $this->assertSame(['admin@example.com'], $shown('', 'admins'));
        $this->assertSame(['later@example.com'], $shown('', 'no-account'));
        $this->assertSame(['guest@example.com'], $shown('', 'unconfirmed'));
        $this->assertSame(['guest@example.com'], $shown('', 'unlisted'));
        $this->get('/admin/users')->assertRedirect('/admin/member-list');
    }

    #[Test]
    public function an_account_can_be_deleted_but_nobody_can_delete_or_demote_themselves(): void
    {
        Log::spy();
        $user = User::factory()->create();

        Livewire::test(ManageMemberList::class)
            ->call('deleteAccount', $user)->assertDispatched('notify', type: 'success')
            ->call('deleteAccount', $this->admin)->assertDispatched('notify', type: 'error', message: 'Cannot delete yourself')
            ->call('setAdmin', ' ADMIN@example.com', false)->assertDispatched('notify', type: 'error');

        $this->assertModelMissing($user);
        $this->assertTrue($this->admin->refresh()->is_admin);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'User deleted by admin'
            && $context['admin_id'] === $this->admin->id && $context['deleted_user_id'] === $user->id);
    }

    #[Test]
    public function an_admin_changing_somebodys_address_sends_them_a_new_confirmation(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        Livewire::test(EditUser::class, ['user' => $user])->set('email', 'changed@example.com')->call('save')->assertHasNoErrors();

        $this->assertNull($user->refresh()->email_verified_at);
        Notification::assertSentTo($user, VerifyEmail::class);
    }

    /** @return Testable<ManageMemberList> */
    private function check(string $pasted): Testable
    {
        return Livewire::test(ManageMemberList::class)->set('pasted', $pasted)->call('checkChanges');
    }

    /** @return list<string> */
    private function listed(): array
    {
        return MemberEmail::query()->orderBy('email')->pluck('email')->all();
    }
}
