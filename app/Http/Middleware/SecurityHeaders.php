<?php

namespace OGame\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fork-original, best-effort (NOT documented upstream).
 *
 * Baseline browser-side hardening for every response. The CSP deliberately
 * keeps 'unsafe-inline' for scripts/styles: the legacy page JS lives inline
 * in the blade layouts and rewriting it all to external modules is out of
 * scope; the policy still blocks injected external scripts, framing of the
 * game, script sending to foreign origins and form posts elsewhere, which
 * blunts the impact of any XSS that slips through.
 */
class SecurityHeaders
{
    /**
     * Content-Security-Policy.
     *
     * - frame-src allows https embeds (payment provider overlay iframes).
     * - connect-src allows ws/wss on any host: the Reverb endpoint is set per
     *   deployment (REVERB_HOST) and must not require a CSP edit.
     * - frame-ancestors 'self' + X-Frame-Options: the game must never be
     *   framed by third parties (clickjacking).
     * - script-src needs 'unsafe-inline' AND 'unsafe-eval': the legacy
     *   game bundle initializes eventbox timers, progress bars and option
     *   widgets through eval() and string-based setTimeout; without
     *   'unsafe-eval' the countdown timers silently die. The hardening
     *   that matters here stays: no external script sources, no data
     *   exfiltration (connect-src 'self' + ws), no framing, no foreign
     *   form posts.
     */
    private const CSP = "default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval'; "
        . "style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; "
        . "connect-src 'self' ws: wss:; frame-src 'self' https:; "
        . "frame-ancestors 'self'; base-uri 'self'; form-action 'self'; object-src 'none'";

    /**
     * Add the hardening headers to every response, including AJAX replies.
     */
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        $response->headers->set('Content-Security-Policy', self::CSP);

        // HSTS only makes sense (and is only safe) on responses served over https.
        if ($request->secure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }
}
