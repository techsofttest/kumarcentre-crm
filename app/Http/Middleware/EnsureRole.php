<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRole
{
    /**
     * Handle an incoming request.
     * Restrict access to active users with one of the specified roles.
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if ($user->is_active === false) {
            return response()->json(['message' => 'Account is deactivated.'], 403);
        }

        $userRole = strtolower($user->role->value ?? (string) $user->role);
        $allowed = array_map('strtolower', $roles);

        if (in_array('admin', $allowed, true)) {
            $allowed = array_unique(array_merge($allowed, ['super_admin', 'administrator']));
        }

        if (! in_array($userRole, $allowed, true)) {
            return response()->json([
                'message' => 'Unauthorized. You do not have permission to access this resource.',
            ], 403);
        }

        return $next($request);
    }
}
