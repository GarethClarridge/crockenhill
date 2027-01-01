<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\UpdateMemberList;
use App\Models\MemberEmail;
use App\Models\User;
use App\Services\Members\MemberAccess;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The way back in when no administrator can log in, for somebody with access to the server. Permanent.
 */
class RecoverAdminAccess extends Command
{
    protected $signature = 'members:recover-admin {email : The address of an existing account}';

    protected $description = 'Make an existing account a confirmed, approved administrator';

    public function handle(UpdateMemberList $updateMemberList, MemberAccess $memberAccess): int
    {
        $email = MemberEmail::normalise((string) $this->argument('email'));
        $user = User::query()->where('email', $email)->first();

        // The accounts table ignores accents when it compares, so it can offer "zoë@" for "zoe@".
        if (! $user instanceof User || $user->email !== $email) {
            $this->error('No account has that address. Sign up on the website first, then run this again.');

            return self::FAILURE;
        }

        $this->table(['Account', 'Email confirmed', "On the members' list", 'Administrator'], [[
            $user->name,
            $user->hasVerifiedEmail() ? 'Yes' : 'No',
            $memberAccess->isListed($user->email) ? 'Yes' : 'No',
            $user->is_admin ? 'Yes' : 'No',
        ]]);

        if (! $this->confirm('Make all three "Yes" for this account?')) {
            return self::FAILURE;
        }

        $updateMemberList->approve($user->email, null);
        $user->refresh();
        $user->is_admin = true;
        $user->email_verified_at ??= now();
        $user->save();
        $updateMemberList->setAdmin($user->email, true);

        Log::warning('Admin access recovered from the command line', ['target_user_id' => $user->id]);
        $this->info('Done. This account can use the admin pages now.');

        return self::SUCCESS;
    }
}
