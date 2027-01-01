<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Members;

use App\Actions\UpdateMemberList;
use App\Data\MemberListPlan;
use App\Exceptions\MemberListChangeRefused;
use App\Livewire\Traits\WithAdminDelete;
use App\Livewire\Traits\WithAdminSave;
use App\Livewire\Traits\WithNotifications;
use App\Models\MemberEmail;
use App\Models\User;
use App\Services\Members\MemberAccess;
use App\Services\Members\MemberListPlanner;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Everybody who may use the members' area or has an account on the website, in one list.
 */
class ManageMemberList extends Component
{
    use WithAdminDelete, WithAdminSave, WithNotifications;

    /** @var array<string, string> */
    public const array GROUPS = [
        'admins' => 'Admins',
        'no-account' => 'No account yet',
        'unconfirmed' => 'Address not confirmed',
        'unlisted' => "Not on the members' list",
    ];

    private const int MAX_PASTED_LENGTH = 200000;

    public string $pasted = '';

    /** @var list<string> Addresses listed twice that the administrator has ticked. */
    public array $confirmedShared = [];

    public bool $confirmRemovals = false;

    public string $newEmail = '';

    public bool $newIsAdmin = false;

    #[Url(except: '')]
    public string $search = '';

    /** One of GROUPS, or everybody. */
    #[Url(except: '')]
    public string $group = '';

    #[Locked]
    public bool $checking = false;

    /** The changes on the screen, so that approving cannot do anything else. */
    #[Locked]
    public string $shownFingerprint = '';

    public function checkChanges(): void
    {
        $this->validate(['pasted' => ['required', 'string', 'max:'.self::MAX_PASTED_LENGTH]], [
            'pasted.required' => 'Paste the email addresses first.',
        ]);

        $this->reset('confirmedShared', 'confirmRemovals');
        $this->checking = true;
    }

    public function updatedPasted(): void
    {
        $this->reset('checking', 'confirmedShared', 'confirmRemovals');
    }

    public function approveChanges(UpdateMemberList $updateMemberList): void
    {
        $this->authorizeAdmin();

        if (! $this->checking || strlen($this->pasted) > self::MAX_PASTED_LENGTH) {
            return;
        }

        $this->resetErrorBag();
        $plan = $this->plan();

        if ($plan->removed !== [] && ! $this->confirmRemovals) {
            $this->addError('confirmRemovals', 'Tick this to say that these people should lose access.');

            return;
        }

        $this->change('Members list updated from the contact list', fn (User $admin): array => $updateMemberList->fromContactList(
            $this->pasted,
            $this->confirmedShared,
            $this->shownFingerprint,
            $admin,
        ), function (): void {
            $this->reset('pasted', 'checking', 'confirmedShared', 'confirmRemovals');
            $this->success("Members' list updated");
        });
    }

    public function approveAccount(User $user, UpdateMemberList $updateMemberList): void
    {
        $this->authorizeAdmin();

        $this->change('Account approved for members access', function (User $admin) use ($user, $updateMemberList): array {
            $updateMemberList->approve($user->email, $admin);

            return ['target_user_id' => $user->id];
        }, fn () => $this->success("{$user->name} can use the members' area"));
    }

    public function addEmail(UpdateMemberList $updateMemberList): void
    {
        $this->authorizeAdmin();

        $this->newEmail = MemberEmail::normalise($this->newEmail);
        $this->validate(['newEmail' => ['required', 'email:filter', 'max:255']], attributes: ['newEmail' => 'email address']);

        $this->change('Address approved for members access', function (User $admin) use ($updateMemberList): array {
            $updateMemberList->approve($this->newEmail, $admin);

            if ($this->newIsAdmin) {
                $updateMemberList->setAdmin($this->newEmail, true);
            }

            return ['target_user_email' => $this->sanitizeForLog($this->newEmail), 'make_admin' => $this->newIsAdmin];
        }, function (): void {
            $this->reset('newEmail', 'newIsAdmin');
            $this->success('Address added');
        });
    }

    public function removeEmail(MemberEmail $entry, UpdateMemberList $updateMemberList): void
    {
        $this->authorizeAdmin();

        $this->change('Address removed from the members list', fn (User $admin): array => [
            'member_email_id' => $entry->id,
            'admins_removed' => $updateMemberList->removeOne($entry, $admin),
        ], fn () => $this->success('Address removed'));
    }

    public function setAdmin(string $email, bool $isAdmin, UpdateMemberList $updateMemberList): void
    {
        $this->authorizeAdmin();

        if (MemberEmail::normalise($email) === auth()->user()?->email) {
            $this->error('You cannot change whether you are an admin yourself');

            return;
        }

        $this->change('User admin status toggled', function () use ($email, $isAdmin, $updateMemberList): array {
            $updateMemberList->setAdmin($email, $isAdmin);

            return ['target_user_email' => $this->sanitizeForLog($email), 'new_is_admin' => $isAdmin];
        }, fn () => $this->success($isAdmin ? 'Admin granted' : 'Admin revoked'));
    }

    public function deleteAccount(User $user): void
    {
        $this->authorizeAdmin();

        if ($user->id === auth()->id()) {
            $this->error('Cannot delete yourself');

            return;
        }

        $this->adminDelete($user, 'User deleted by admin', [
            'deleted_user_id' => $user->id,
            'deleted_user_email' => $this->sanitizeForLog($user->email),
        ]);

        $this->success('Account deleted');
    }

    public function render(MemberAccess $memberAccess): View
    {
        $entries = MemberEmail::query()->orderBy('email')->get();
        $accounts = User::query()
            ->select(['id', 'name', 'email', 'is_admin', 'email_verified_at', 'member_approval_requested_at', 'created_at'])
            ->withCount('tokens')
            ->orderBy('name')
            ->get()
            ->keyBy('email');

        $plan = $this->checking ? $this->plan() : null;
        $fingerprint = $plan?->fingerprint() ?? '';

        if ($this->shownFingerprint !== $fingerprint) {
            $this->shownFingerprint = $fingerprint;
            $this->confirmRemovals = false;
        }

        return view('livewire.admin.members.manage-member-list', [
            'listIsRequired' => $memberAccess->listIsRequired(),
            'entries' => $entries,
            'accounts' => $accounts,
            'people' => $this->people($accounts, $entries),
            'plan' => $plan,
            'unlisted' => $this->unlisted($accounts, $entries),
            'unconfirmedCount' => $accounts->whereNull('email_verified_at')->count(),
            'ownAddressMissing' => ! $entries->contains('email', auth()->user()?->email),
        ])->layout('layouts.admin', ['title' => 'Members and accounts', 'heading' => 'Members and accounts']);
    }

    private function plan(): MemberListPlan
    {
        return app(MemberListPlanner::class)->plan($this->pasted, $this->confirmedShared);
    }

    /**
     * One row for each address on the list or with an account, after the search and the chosen group.
     *
     * @param  Collection<array-key, User>  $accounts
     * @param  Collection<int, MemberEmail>  $entries
     * @return list<array{email: string, account: ?User, entry: ?MemberEmail, isAdmin: bool}>
     */
    private function people(Collection $accounts, Collection $entries): array
    {
        $listed = $entries->keyBy('email');
        $search = mb_strtolower(trim($this->search));
        $people = [];

        foreach ($accounts->keys()->merge($listed->keys())->unique() as $email) {
            $email = (string) $email;
            $account = $accounts->get($email);
            $entry = $listed->get($email);
            $isAdmin = ($account->is_admin ?? false) || ($entry->make_admin ?? false);

            $inGroup = match ($this->group) {
                'admins' => $isAdmin,
                'no-account' => $account === null,
                'unconfirmed' => $account !== null && $account->email_verified_at === null,
                'unlisted' => $entry === null,
                default => true,
            };

            if ($inGroup && ($search === '' || str_contains(mb_strtolower($email.' '.$account?->name), $search))) {
                $people[] = ['email' => $email, 'account' => $account, 'entry' => $entry, 'isAdmin' => $isAdmin];
            }
        }

        usort($people, fn (array $a, array $b): int => strcasecmp($a['account']->name ?? $a['email'], $b['account']->name ?? $b['email']));

        return $people;
    }

    /**
     * Confirmed accounts that are not on the list: those who asked come first, the longest wait at the top.
     *
     * @param  Collection<array-key, User>  $accounts
     * @param  Collection<int, MemberEmail>  $entries
     * @return Collection<array-key, User>
     */
    private function unlisted(Collection $accounts, Collection $entries): Collection
    {
        $listed = $entries->pluck('email')->flip();

        return $accounts
            ->whereNotNull('email_verified_at')
            ->reject(fn (User $user): bool => $listed->has($user->email))
            ->sortBy(fn (User $user): string => $user->member_approval_requested_at?->toIso8601String() ?? 'never');
    }

    /**
     * @param  callable(User): array<string, mixed>  $change
     * @param  callable(): mixed  $done
     */
    private function change(string $logAction, callable $change, callable $done): void
    {
        $admin = auth()->user();
        abort_unless($admin instanceof User, 403);

        try {
            $this->adminSave(fn (): array => $change($admin), $logAction);
        } catch (MemberListChangeRefused $refusal) {
            $this->error($refusal->getMessage());

            return;
        }

        $done();
    }
}
