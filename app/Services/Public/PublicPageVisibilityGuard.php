<?php

declare(strict_types=1);

namespace App\Services\Public;

use App\Enums\PageArea;
use App\Models\Page;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Service for enforcing visibility and authentication rules for public-facing pages.
 *
 * This guard ensures that administrative pages are restricted to authorized users
 * and that members-only areas are kept to church members,
 * providing a centralized layer for page-level access control.
 */
class PublicPageVisibilityGuard
{
    /**
     * Enforce visibility rules for the given page.
     *
     * Checks if the page requires administrative access or belongs to the
     * members area. Returns a RedirectResponse if the user must be
     * redirected to login or verification pages, or null if access is granted.
     *
     * @param  Page|null  $page  The page to check visibility for
     * @return RedirectResponse|null A redirect if requirements aren't met, or null
     *
     * @throws HttpException When admin access is denied
     */
    public function enforce(?Page $page): ?RedirectResponse
    {
        if (! $page instanceof Page) {
            return null;
        }

        $user = Auth::user();

        if ($page->isAdminOnly() && ($user === null || ! $user->canAccessAdmin())) {
            abort(403, 'Unauthorized action.');
        }

        // Members-area pages need what the routes' `auth`, `verified` and `member` middleware need.
        if ($page->area === PageArea::Members) {
            if ($user === null) {
                return redirect()->guest(route('login'));
            }

            if (! $user->hasVerifiedEmail()) {
                return redirect()->guest(route('verification.notice'));
            }

            if (! $user->canAccessMembersArea()) {
                return redirect()->route('member-approval');
            }
        }

        return null;
    }
}
