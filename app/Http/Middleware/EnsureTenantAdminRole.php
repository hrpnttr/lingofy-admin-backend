<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantAdminRole
{
    /**
     * Allow the request only when the signed-in staff member has one of the given roles.
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $admin = $request->attributes->get('tenant_admin');

        if ($admin === null || ! in_array($admin->role, $roles, true)) {
            return response()->json(['message' => 'You do not have access to this area.'], 403);
        }

        return $next($request);
    }
}
