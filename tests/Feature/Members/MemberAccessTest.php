<?php

declare(strict_types=1);

namespace Tests\Feature\Members;

use App\Actions\UpdateMemberList;
use App\Enums\ApiTokenAbility;
use App\Enums\TalkType;
use App\Livewire\Auth\MemberApproval;
use App\Livewire\Auth\Register;
use App\Livewire\SearchSite;
use App\Mail\MemberApprovalRequested;
use App\Models\MemberEmail;
use App\Models\Page;
use App\Models\Sermon;
use App\Models\Song;
use App\Models\SongVideo;
use App\Models\User;
use App\Services\Sermon\SermonExposurePolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Who can use the members' area once the members' list decides.
 */
class MemberAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['church.members.list_required' => true, 'church.talks.public_types' => ['sermon']]);
    }

    /**
     * @return array<string, array{callable(): string}>
     */
    public static function membersOnlyAddresses(): array
    {
        return [
            'members home' => [fn (): string => route('members.home')],
            'services' => [fn (): string => route('church.services.index')],
            'one service' => [fn (): string => route('church.services.show', ['2026-12-06', 'morning'])],
            'songs' => [fn (): string => route('church.songs.index')],
            'one song' => [fn (): string => route('church.songs.show', Song::factory()->create())],
            'a song recording' => [fn (): string => route('church.song-videos.show', SongVideo::factory()->create())],
        ];
    }

    /**
     * @param  callable(): string  $address
     */
    #[Test]
    #[DataProvider('membersOnlyAddresses')]
    public function a_confirmed_account_that_is_not_on_the_list_is_sent_to_ask_for_approval(callable $address): void
    {
        $url = $address();

        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get($url)->assertRedirect(route('member-approval'));
        $this->getJson($url)->assertForbidden();
    }

    #[Test]
    public function an_existing_account_gets_in_as_soon_as_its_address_is_listed(): void
    {
        $user = User::factory()->create(['email' => 'mary@example.com']);
        $this->actingAs($user)->get(route('members.home'))->assertRedirect(route('member-approval'));

        MemberEmail::factory()->create(['email' => ' Mary@Example.com ']);

        $this->get(route('members.home'))->assertOk()->assertSee('Past services')->assertSee('Songs we sing');
        $this->get(route('church.songs.index'))->assertOk();
        $this->get(route('church.services.index'))->assertOk();
    }

    #[Test]
    public function an_unconfirmed_account_on_the_list_does_not_get_in(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);
        MemberEmail::factory()->create(['email' => $user->email]);

        $this->actingAs($user)->get(route('members.home'))->assertRedirect(route('verification.notice'));
        $this->assertFalse($user->canAccessMembersArea());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function similarAddresses(): array
    {
        return [
            'dots' => ['john.smith@gmail.com'],
            'plus' => ['johnsmith+church@gmail.com'],
            'accent' => ['jöhnsmith@gmail.com'],
            'domain' => ['johnsmith@googlemail.com'],
        ];
    }

    #[Test]
    #[DataProvider('similarAddresses')]
    public function a_similar_address_does_not_match(string $listed): void
    {
        MemberEmail::factory()->create(['email' => $listed]);

        $this->assertFalse(User::factory()->create(['email' => 'johnsmith@gmail.com'])->canAccessMembersArea());
    }

    #[Test]
    public function members_only_talks_pages_and_search_results_are_for_members(): void
    {
        $talk = Sermon::factory()->create(['content_type' => TalkType::ChildrensTalk]);
        Page::factory()->create(['area' => 'members', 'slug' => 'rotas', 'heading' => 'Zebra rotas']);
        $url = app(SermonExposurePolicy::class)->canonicalUrl($talk);
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->get($url)->assertRedirect(route('login'));
        $this->get(route('sermons.transcript', $talk))->assertRedirect(route('login'));
        $this->get('/members/rotas')->assertRedirect(route('member-approval'));
        Livewire::test(SearchSite::class)->set('q', 'zebra')->assertDontSee('Zebra rotas');

        MemberEmail::factory()->create(['email' => $user->email]);

        $this->get($url)->assertOk();
        $this->get('/members/rotas')->assertOk();
        Livewire::test(SearchSite::class)->set('q', 'zebra')->assertSee('Zebra rotas');
    }

    #[Test]
    public function public_pages_stay_open_to_everybody(): void
    {
        $sermon = Sermon::factory()->create();
        $url = app(SermonExposurePolicy::class)->canonicalUrl($sermon);

        $this->get('/')->assertOk();
        $this->get($url)->assertOk();
        $this->actingAs(User::factory()->create())->get($url)->assertOk();
    }

    #[Test]
    public function an_admin_must_be_on_the_list_too(): void
    {
        $admin = User::factory()->crockenhillAdmin()->create();
        $this->actingAs($admin)->get(route('admin.member-list'))->assertForbidden();

        $entry = MemberEmail::factory()->create(['email' => $admin->email]);
        $this->get(route('admin.member-list'))->assertOk();

        $entry->delete();
        $this->get(route('admin.member-list'))->assertForbidden();
    }

    #[Test]
    public function an_upload_token_stops_working_when_its_account_leaves_the_list(): void
    {
        $admin = User::factory()->crockenhillAdmin()->create();
        $entry = MemberEmail::factory()->approved()->create(['email' => $admin->email]);
        $token = $admin->createToken('Uploader', [ApiTokenAbility::MediaProcess->value])->plainTextToken;
        $address = '/api/media/processing/'.Str::uuid().'/status';

        $this->withToken($token)->getJson($address)->assertNotFound();

        $entry->delete();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson($address)->assertForbidden();
    }

    #[Test]
    public function changing_the_address_ends_access_until_the_new_one_is_confirmed(): void
    {
        $user = User::factory()->create(['email' => 'old@example.com']);
        MemberEmail::factory()->create(['email' => 'old@example.com']);
        MemberEmail::factory()->create(['email' => 'new@example.com']);
        $this->assertTrue($user->canAccessMembersArea());

        $user->update(['name' => 'Another Name']);
        $this->assertTrue($user->canAccessMembersArea());

        $user->update(['email' => 'new@example.com']);
        $this->assertNull($user->refresh()->email_verified_at);
        $this->assertFalse($user->canAccessMembersArea());

        $user->markEmailAsVerified();
        $this->assertTrue($user->canAccessMembersArea());
    }

    #[Test]
    public function asking_for_approval_emails_the_operator_once_without_naming_anybody(): void
    {
        Mail::fake();
        config(['media-processing.email.admin_email' => 'operator@example.com']);
        $user = User::factory()->create(['name' => 'Peter Example']);

        $page = Livewire::actingAs($user)->test(MemberApproval::class)->assertSee('Ask to be approved');
        $page->call('ask')->assertSee("We've passed on your request");
        $page->call('ask');

        $this->assertNotNull($user->refresh()->member_approval_requested_at);
        Mail::assertQueuedCount(1);
        Mail::assertQueued(MemberApprovalRequested::class, function (MemberApprovalRequested $mail) use ($user): bool {
            $mail->assertDontSeeInHtml($user->name);
            $mail->assertDontSeeInHtml($user->email);
            $mail->assertSeeInHtml(route('admin.member-list'));

            return $mail->hasTo('operator@example.com');
        });
    }

    #[Test]
    public function the_approval_page_needs_a_confirmed_login_and_sends_members_on(): void
    {
        $this->get(route('member-approval'))->assertRedirect(route('login'));

        $user = User::factory()->create(['email_verified_at' => null]);
        $this->actingAs($user)->get(route('member-approval'))->assertRedirect(route('verification.notice'));

        $user->markEmailAsVerified();
        $this->get(route('member-approval'))->assertOk()->assertSee('different email address');

        MemberEmail::factory()->create(['email' => $user->email]);
        $this->get(route('member-approval'))->assertRedirect(route('members.home'));
    }

    #[Test]
    public function signing_up_looks_the_same_whether_or_not_the_address_is_listed(): void
    {
        Notification::fake();
        MemberEmail::factory()->create(['email' => 'listed@example.com']);

        foreach (['listed@example.com', 'unlisted@example.com'] as $email) {
            Livewire::test(Register::class)
                ->set('name', 'Somebody')
                ->set('email', $email)
                ->set('password', 'StrongPass123!@#Unique')
                ->set('password_confirmation', 'StrongPass123!@#Unique')
                ->call('register')
                ->assertHasNoErrors()
                ->assertRedirect(route('verification.notice'));

            $this->get(route('members.home'))->assertRedirect(route('verification.notice'));
            auth()->logout();
        }
    }

    #[Test]
    public function trying_many_addresses_to_see_which_have_accounts_is_limited(): void
    {
        $user = User::factory()->create();
        $page = Livewire::test(Register::class)->set('name', 'Somebody')->set('email', $user->email);

        foreach (range(1, 3) as $attempt) {
            $page->call('register')->assertHasErrors(['email' => 'unique']);
        }

        $page->call('register')->assertSet('error', fn (string $error): bool => str_contains($error, 'Too many'));
    }

    #[Test]
    public function the_login_and_sign_up_pages_say_they_are_for_members(): void
    {
        $this->get(route('login'))->assertOk()
            ->assertSee('This is for church members')
            ->assertSee('You don\'t need an account', false)
            ->assertSee('href="'.route('register').'"', false);

        $this->get(route('register'))->assertOk()
            ->assertSee('This is for church members')
            ->assertSee("the email address the church has for you on the members' contact list", false)
            ->assertSee('ask us to approve it');
    }

    #[Test]
    public function until_the_list_decides_any_confirmed_account_gets_in_and_sign_up_is_not_offered(): void
    {
        config(['church.members.list_required' => false]);

        $this->get(route('login'))->assertOk()->assertDontSee('href="'.route('register').'"', false);
        $this->actingAs(User::factory()->create())->get(route('members.home'))->assertOk();
    }

    #[Test]
    public function the_menu_offers_the_right_links(): void
    {
        $songs = 'href="'.route('church.songs.index').'"';

        $this->get('/christ')->assertSee("Members' log in")->assertDontSee($songs, false)->assertDontSee('Log out');

        $user = User::factory()->create();
        $this->actingAs($user)->get('/christ')->assertSee("Members' area")->assertSee('Log out')->assertDontSee($songs, false);

        MemberEmail::factory()->create(['email' => $user->email]);
        $this->get('/christ')->assertSee($songs, false);
    }

    #[Test]
    public function the_recovery_command_restores_an_admin(): void
    {
        $user = User::factory()->create(['email' => 'operator@example.com', 'email_verified_at' => null]);

        $this->artisan('members:recover-admin', ['email' => 'nobody@example.com'])->assertFailed();
        $this->artisan('members:recover-admin', ['email' => 'operator@example.com'])
            ->expectsConfirmation('Make all three "Yes" for this account?', 'no')
            ->assertFailed();
        $this->assertFalse($user->refresh()->canAccessAdmin());

        $this->artisan('members:recover-admin', ['email' => 'Operator@Example.com'])
            ->expectsConfirmation('Make all three "Yes" for this account?', 'yes')
            ->assertSuccessful();
        $this->assertTrue($user->refresh()->canAccessAdmin());
    }

    #[Test]
    public function a_change_to_one_address_leaves_an_account_that_differs_only_by_an_accent_alone(): void
    {
        $operator = User::factory()->admin()->create();
        $other = User::factory()->admin()->create(['email' => 'zoë@example.com', 'member_approval_requested_at' => now()]);
        $list = app(UpdateMemberList::class);
        $list->approve('zoe@example.com', $operator);

        $this->assertNotNull($other->refresh()->member_approval_requested_at);

        $removed = $list->removeOne(MemberEmail::query()->where('email', 'zoe@example.com')->sole(), $operator);

        $this->assertSame([], $removed);
        $this->assertTrue($other->refresh()->is_admin);
        $this->artisan('members:recover-admin', ['email' => 'zoe@example.com'])
            ->expectsOutputToContain('No account has that address')
            ->assertFailed();
    }
}
