<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminUser
{
    /**
     * Handle an incoming request.
     * Restrict administration and clinic schedule alteration to admin role only.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $user->is_active === false || ! in_array(strtolower($user->role->value ?? (string) $user->role), ['admin', 'super_admin', 'administrator'], true)) {
            return response()->json([
                'message' => 'Unauthorized. Only clinic administrators are permitted to view or modify clinic operating schedules.',
            ], 403);
        }

        return $next($request);
    }
}
