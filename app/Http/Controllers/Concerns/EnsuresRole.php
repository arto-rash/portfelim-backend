<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;

/**
 * In-controller role check for endpoints whose route group mixes audiences
 * (mirrors AdminController::ensureAdmin). Prefer the `role:` route middleware
 * for whole groups.
 */
trait EnsuresRole
{
    protected function ensureRole(Request $request, string ...$roles): void
    {
        abort_unless(
            in_array($request->user()?->role, $roles, true),
            403,
            trans('auth.wrong_role'),
        );
    }
}
