<?php

use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // System-to-system requests: no session or CSRF, checked by the link token instead.
        then: fn () => Route::middleware('throttle:600,1')->group(__DIR__.'/../routes/link.php'),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The database server is off: say so, instead of a general error. With APP_DEBUG=true developers still see the details.
        $exceptions->render(function (Throwable $e, Request $request) {
            // Inside a page the database's error is wrapped in the page's own.
            while (! $e instanceof QueryException && $e->getPrevious()) {
                $e = $e->getPrevious();
            }
            $lost = new class
            {
                use DetectsLostConnections {
                    causedByLostConnection as public;
                }
            };
            // A table or the whole database is gone: say how to bring it back.
            $gone = preg_match('/no such table|Database file at path|Base table or view not found|Unknown database|Undefined table|database ".+" does not exist|Invalid object name|Cannot open database/i', $e->getMessage()) === 1;
            if (config('app.debug') || $request->expectsJson() || $request->hasHeader('X-Livewire')) {
                return null;
            }
            if ($gone) {
                return response()->view('errors.database-gone', status: 503);
            }
            if (! $e instanceof QueryException || ! ($lost->causedByLostConnection($e) || preg_match('/connection to server .+ failed|could not translate host name|Connection refused/is', $e->getMessage()) === 1)) {
                return null;
            }

            return response()->view('errors.database', status: 503);
        });
    })->create();
