<?php

use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
        $middleware->alias([
            'must-change-password' => EnsurePasswordChanged::class,
            'has-employee' => \App\Http\Middleware\EnsureHasEmployee::class,
        ]);
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('home'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // Errors render as in-app pages instead of the bare error view. With APP_DEBUG on, Laravel's debug page stays.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            if ($request->expectsJson()) {
                return $response;
            }
            $status = $response->getStatusCode();
            // An Inertia form post or other non-GET visit that fails stays on the page with a message. Rendering an error
            // page here would put the POST URL (e.g. /heartbeat) in the address bar, and reloading it gives a 405.
            if ($request->header('X-Inertia') && ! $request->isMethod('GET') && ! config('app.debug')) {
                $flash = match (true) {
                    $status === 403 => $e instanceof HttpExceptionInterface && $e->getMessage() !== '' && $e->getMessage() !== 'This action is unauthorized.'
                        ? $e->getMessage() : 'You do not have permission to do that.',
                    $status === 419 => 'Your session expired. Reload the page and try again.',
                    $status === 429 => 'Too many attempts. Wait a moment and try again.',
                    $status === 404 => 'That item no longer exists. Reload the page.',
                    $status >= 500 => 'Something went wrong and it was not saved. Try again in a minute.',
                    default => null,
                };
                if ($flash !== null) {
                    return back(303)->with('error', $flash);
                }
            }
            if ($status === 403 && $request->user()) {
                return Inertia::render('Errors/Forbidden', ['message' => 'You do not have access to this page.'])
                    ->toResponse($request)->setStatusCode(403);
            }
            $pages = [
                404 => ['Page not found', 'This page does not exist or was moved.'],
                // A form or background URL opened directly (GET on a POST-only route): treat it like a missing page.
                405 => ['Page not found', 'This page does not exist or was moved.'],
                419 => ['Session expired', 'Your session expired. Reload the page to continue.'],
                429 => ['Too many requests', 'You are going too fast. Wait a moment, then reload.'],
                500 => ['Something went wrong', 'The problem has been logged. Reload the page, or try again in a few minutes.'],
                503 => ['Back soon', 'The app is down for maintenance. Reload in a few minutes.'],
            ];
            if (isset($pages[$status]) && ! config('app.debug')) {
                [$title, $message] = $pages[$status];

                return Inertia::render('Errors/Error', ['status' => $status, 'title' => $title, 'message' => $message])
                    ->toResponse($request)->setStatusCode($status);
            }

            return $response;
        });
    })->create();
