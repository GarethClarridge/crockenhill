<?php

declare(strict_types=1);

namespace App\Services\Members;

use App\Models\MemberEmail;
use App\Models\User;

/**
 * Decides who may use the members' area: somebody who has confirmed an email address that is on the
 * members' list. Every other check asks this one, through User::canAccessMembersArea().
 *
 * The list is read again on each request, so taking an address off it ends that account's access at
 * once, in sessions and API tokens already open too.
 */
class MemberAccess
{
    /** @var array<string, bool> Answers kept for one request, as a page can ask many times. */
    private array $listed = [];

    /**
     * Whether the list decides yet. Until it does, a confirmed address is enough.
     */
    public function listIsRequired(): bool
    {
        return config()->boolean('church.members.list_required');
    }

    public function allows(User $user): bool
    {
        return $user->hasVerifiedEmail()
            && (! $this->listIsRequired() || $this->isListed($user->email));
    }

    /**
     * Whether an account with this address may be made an administrator.
     */
    public function mayBeAdmin(string $email): bool
    {
        return ! $this->listIsRequired() || $this->isListed($email);
    }

    public function isListed(string $email): bool
    {
        $email = MemberEmail::normalise($email);

        return $this->listed[$email] ??= MemberEmail::query()->where('email', $email)->exists();
    }

    /**
     * Whether this account is an administrator, or will be once it has confirmed its address.
     */
    public function isOrWillBeAdmin(User $user): bool
    {
        return $user->is_admin || MemberEmail::query()->where('email', $user->email)->where('make_admin', true)->exists();
    }

    public function forget(): void
    {
        $this->listed = [];
    }
}
