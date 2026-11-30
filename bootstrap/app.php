<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use OGame\Http\Middleware\Admin;
use OGame\Http\Middleware\CheckBanned;
use OGame\Http\Middleware\CheckFirstLogin;
use OGame\Http\Middleware\CloudflareForwardedProto;
use OGame\Http\Middleware\GlobalGame;
use OGame\Http\Middleware\Locale;
use OGame\Http\Middleware\SecurityHeaders;
use OGame\Http\Middleware\ServerTiming;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['middleware' => ['web', 'auth']],
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Scheme parity: trust the reverse proxy's X-Forwarded-* headers so an
        // https-served site generates https URLs (assets, redirects, mail and
        // websocket config) while an http-served site stays on http. Without
        // this, a TLS-terminating proxy makes every request look like http to
        // Laravel and the page gets mixed/insecure content. Narrow the list to
        // your proxy CIDRs via TRUSTED_PROXIES if the app is ever exposed
        // directly.
        // The "*" wildcard must stay a plain string: Laravel only triggers its
        // trust-every-caller fast path for the string form (an array ['*'] is
        // treated as a literal IP pattern and never matches). Comma-separated
        // CIDRs in the env string are split by the middleware itself.
        $middleware->trustProxies(at: trim((string) env('TRUSTED_PROXIES', '*')));

        // The external nginx hop may overwrite X-Forwarded-Proto with its own
        // scheme, clobbering what Cloudflare set. Cf-Visitor/Cf-Connecting-Ip
        // survive the hop and carry the true client scheme, so restore the
        // proto header from them before TrustProxies consumes it. Must be
        // prepended: global middleware (TrustProxies included) runs after
        // prepends.
        $middleware->prepend(CloudflareForwardedProto::class);

        // Browser hardening headers on every response (appended so it decorates
        // the final response, AJAX/JSON replies included).
        $middleware->append(SecurityHeaders::class);

        $middleware->prepend(ServerTiming::class);

        // Locale must be APPENDED (not prepended) to the web group so that it executes
        // after StartSession. Prepending would place it before StartSession, making
        // $request->hasSession() return false and breaking session-based locale reading.
        // Appending still guarantees the locale is set before any route-specific middleware
        // (auth, globalgame, firstlogin) runs.
        $middleware->web(append: [Locale::class]);
        $middleware->alias([
            'globalgame' => GlobalGame::class,
            'locale' => Locale::class,
            'admin' => Admin::class,
            'firstlogin' => CheckFirstLogin::class,
            'banned' => CheckBanned::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
    })
    ->create();
