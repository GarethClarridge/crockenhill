<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Actions\UpdateMemberList;
use App\Models\User;
use Illuminate\Auth\Events\Verified;

/**
 * Makes somebody an administrator if that was decided before they signed up. It waits until they have
 * confirmed the address, as anybody can type somebody else's when they sign up.
 */
class GrantAdvanceAdminAccess
{
    public function __construct(private readonly UpdateMemberList $updateMemberList) {}

    public function handle(Verified $event): void
    {
        if ($event->user instanceof User) {
            $this->updateMemberList->grantAdvanceAdmin($event->user);
        }
    }
}
