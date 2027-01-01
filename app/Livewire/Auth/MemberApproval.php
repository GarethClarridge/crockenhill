<?php

declare(strict_types=1);

namespace App\Livewire\Auth;

use App\Mail\MemberApprovalRequested;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;
use Livewire\Component;
use Livewire\Features\SupportRedirects\Redirector;

/**
 * Shown to somebody who has confirmed an address that is not on the members' list.
 */
class MemberApproval extends Component
{
    public function mount(): Redirector|RedirectResponse|null
    {
        return $this->user()->canAccessMembersArea() ? redirect()->route('members.home') : null;
    }

    public function ask(): Redirector|RedirectResponse|null
    {
        $user = $this->user();

        if (! $user->hasVerifiedEmail()) {
            return redirect()->route('verification.notice');
        }

        if ($user->canAccessMembersArea()) {
            return redirect()->route('members.home');
        }

        // Only the request that sets the time sends the email, so pressing twice sends one.
        $asked = User::query()
            ->whereKey($user->id)
            ->whereNull('member_approval_requested_at')
            ->update(['member_approval_requested_at' => now()]);

        if ($asked === 1) {
            Mail::to(config('media-processing.email.admin_email'))->queue(new MemberApprovalRequested);
        }

        return null;
    }

    public function render(): View
    {
        $user = $this->user();

        return view('livewire.auth.member-approval', [
            'email' => $user->email,
            'hasAsked' => User::query()->whereKey($user->id)->whereNotNull('member_approval_requested_at')->exists(),
        ]);
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
