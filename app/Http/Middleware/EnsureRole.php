<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware gating endpoints by account role, e.g. `role:teacher`
 * or `role:teacher,hirer`. The role check is orthogonal to `is_admin`.
 */
class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        abort_unless(
            in_array($request->user()?->role, $roles, true),
            403,
            trans('auth.wrong_role'),
        );

        return $next($request);
    }
}
