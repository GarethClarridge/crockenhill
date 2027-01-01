<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\MemberEmailSource;
use App\Exceptions\MemberListChangeRefused;
use App\Models\MemberEmail;
use App\Models\User;
use App\Services\Members\MemberAccess;
use App\Services\Members\MemberListPlanner;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The only writer of the members' list. Each change is made whole or not at all.
 *
 * Taking an address off the list also takes away administrator rights from its account. Otherwise
 * adding the address again later would quietly make that account an administrator.
 */
class UpdateMemberList
{
    public function __construct(
        private readonly MemberListPlanner $planner,
        private readonly MemberAccess $memberAccess,
    ) {}

    /**
     * Apply a copy of the contact list, if it still does what the administrator was shown.
     *
     * @param  list<string>  $confirmedShared
     * @return array{added: int, removed: int, admins_removed: list<int>}
     */
    public function fromContactList(string $pasted, array $confirmedShared, string $shownFingerprint, User $admin): array
    {
        return DB::transaction(function () use ($pasted, $confirmedShared, $shownFingerprint, $admin): array {
            $current = MemberEmail::query()->lockForUpdate()->get();
            $plan = $this->planner->plan($pasted, $confirmedShared, $current);

            if ($plan->problem() !== null) {
                throw new MemberListChangeRefused($plan->problem());
            }

            if (! hash_equals($plan->fingerprint(), $shownFingerprint)) {
                throw new MemberListChangeRefused('The list has changed since you checked it. Check the changes again.');
            }

            $adminsRemoved = $this->remove($plan->removed, $admin);

            foreach ($plan->added as $email) {
                $this->add($email, MemberEmailSource::ContactList, $admin);
            }

            foreach ($current->whereIn('email', $plan->adopted) as $entry) {
                $entry->update(['source' => MemberEmailSource::ContactList]);
            }

            return ['added' => count($plan->added), 'removed' => count($plan->removed), 'admins_removed' => $adminsRemoved];
        });
    }

    /**
     * Approve one address by itself, such as a member's second address.
     */
    public function approve(string $email, ?User $admin): void
    {
        DB::transaction(function () use ($email, $admin): void {
            if (MemberEmail::query()->where('email', MemberEmail::normalise($email))->lockForUpdate()->exists()) {
                return;
            }

            $this->add($email, MemberEmailSource::Approved, $admin);
        });
    }

    /**
     * Make somebody an administrator, or stop them being one. If they have no account yet, the members'
     * list remembers it until they have signed up and confirmed the address.
     */
    public function setAdmin(string $email, bool $isAdmin): void
    {
        $email = MemberEmail::normalise($email);

        DB::transaction(function () use ($email, $isAdmin): void {
            $entry = MemberEmail::query()->where('email', $email)->lockForUpdate()->first();
            $accounts = $this->accountsWith([$email]);

            if ($isAdmin && ! $entry && ($accounts->isEmpty() || ! $this->memberAccess->mayBeAdmin($email))) {
                throw new MemberListChangeRefused("Only somebody on the members' list can be an admin. Add their address there first.");
            }

            foreach ($accounts as $user) {
                $user->is_admin = $isAdmin;
                $user->save();
            }

            $entry?->update(['make_admin' => $isAdmin && $accounts->isEmpty()]);
        });
    }

    /**
     * Carry out a decision to make somebody an administrator, now that they have confirmed the address.
     */
    public function grantAdvanceAdmin(User $user): void
    {
        $granted = DB::transaction(function () use ($user): bool {
            // Read under the lock that setAdmin() takes, so that this cannot undo a newer decision.
            $entry = MemberEmail::query()->where('email', $user->email)->lockForUpdate()->first();

            if (! $entry?->make_admin || ! $user->hasVerifiedEmail()) {
                return false;
            }

            $this->setAdmin($user->email, true);

            return true;
        });

        if (! $granted) {
            return;
        }

        $user->refresh();

        Log::warning('Admin access granted to a confirmed address, as decided earlier', ['target_user_id' => $user->id]);
    }

    /**
     * @return list<int> The accounts that stopped being administrators.
     */
    public function removeOne(MemberEmail $entry, User $admin): array
    {
        return DB::transaction(fn (): array => $this->remove([$entry->email], $admin));
    }

    private function add(string $email, MemberEmailSource $source, ?User $admin): void
    {
        $entry = MemberEmail::query()->create([
            'email' => $email,
            'source' => $source,
            'added_by_user_id' => $admin?->id,
        ]);

        foreach ($this->accountsWith([$entry->email]) as $user) {
            $user->member_approval_requested_at = null;
            $user->save();
        }
    }

    /**
     * @param  list<string>  $emails
     * @return list<int>
     */
    private function remove(array $emails, User $admin): array
    {
        if (in_array($admin->email, $emails, true)) {
            throw new MemberListChangeRefused('This would take your own address off the list and lock you out. Nothing has been changed.');
        }

        $adminsRemoved = [];

        foreach ($this->accountsWith($emails)->where('is_admin', true) as $user) {
            $user->is_admin = false;
            $user->save();
            $adminsRemoved[] = $user->id;
        }

        foreach (MemberEmail::query()->whereIn('email', $emails)->get() as $entry) {
            $entry->delete();
        }

        return $adminsRemoved;
    }

    /**
     * The accounts with exactly these addresses. The accounts table ignores accents when it compares,
     * so it can offer "zoë@" for "zoe@"; the members' list does not.
     *
     * @param  list<string>  $emails
     * @return Collection<int, User>
     */
    private function accountsWith(array $emails): Collection
    {
        return User::query()->whereIn('email', $emails)->get()
            ->filter(fn (User $user): bool => in_array($user->email, $emails, true));
    }
}
