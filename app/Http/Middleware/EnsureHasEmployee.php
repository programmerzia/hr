<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Self-service pages belong to staff: the System Admin login has no employee record, so they answer 403 instead of failing. */
class EnsureHasEmployee
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->employee_id, 403, 'This page is for staff. The System Admin account has no employee record.');

        return $next($request);
    }
}
