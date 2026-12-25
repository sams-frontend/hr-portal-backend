<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Allows only Admins and Super Admins. Use after verify.tokens. */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next, string $action = 'import employees'): Response
    {
        if (! in_array((int) $request->user()?->role_id, [1, 2], true)) { // 1 = Super Admin, 2 = Admin
            return response()->json([
                'status' => false,
                'message' => "Only an Admin can {$action}",
            ], 403);
        }

        return $next($request);
    }
}
