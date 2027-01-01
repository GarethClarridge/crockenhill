<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps members-only pages to church members. Runs after `auth` and `verified`.
 */
class EnsureUserIsMember
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->canAccessMembersArea()) {
            return $next($request);
        }

        abort_if($request->expectsJson(), 403, 'This is for church members.');

        return redirect()->route('member-approval');
    }
}
