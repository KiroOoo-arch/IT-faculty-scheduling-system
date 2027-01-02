<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Models\User;

/**
 * Ensures the request comes from an admin user AND has MFA enabled.
 *
 * Unenrolled administrators are restricted: they can authenticate but may only
 * access MFA enrollment functions. All other admin endpoints are blocked until
 * MFA is enabled.
 *
 * If MFA is disabled after enrollment, the account returns to restricted state.
 */
class EnsureUserIsAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // If the user is not authenticated, deny access.
        if (! $user instanceof User) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        // If the user is not an admin role, deny access with 403.
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Forbidden. Admin access required.'], 403);
        }

        // If MFA is not enabled, the admin is restricted to enrollment functions
        // only. Return a restricted response that the frontend can use to redirect
        // the user to the MFA setup screen.
        if (! $user->hasMfaEnabled()) {
            return response()->json([
                'message' => 'MFA enrollment required. Please complete MFA enrollment to access the admin panel.',
                'mfa_enrolled' => false,
                'role' => $user->role,
            ], 403);
        }

        // MFA is enabled: full admin access granted.
        return $next($request);
    }
}