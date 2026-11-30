<?php

namespace OGame\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fork-original, best-effort (NOT documented upstream).
 *
 * Restores the client-facing scheme reported by Cloudflare when an
 * intermediate proxy hop (e.g. a masquerading/forwarding box between the
 * Cloudflare edge and this origin) overwrites X-Forwarded-Proto with its
 * own local scheme. Cloudflare always sends "Cf-Visitor" with the scheme
 * the browser actually used plus "Cf-Connecting-Ip"; those headers survive
 * the hop while X-Forwarded-Proto gets clobbered to "http".
 *
 * Runs before TrustProxies so the restored header is the one that gets
 * consumed. Requests that never passed through Cloudflare (no Cf-*
 * headers) are left untouched: an http visit stays fully http.
 */
class CloudflareForwardedProto
{
    /**
     * Restore the Cf-Visitor scheme into X-Forwarded-Proto before the
     * TrustProxies middleware reads it.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $visitor = $request->headers->get('Cf-Visitor');

        if ($visitor !== null && $request->headers->has('Cf-Connecting-Ip')) {
            $decoded = json_decode((string) $visitor, true);

            if (is_array($decoded) && ($decoded['scheme'] ?? '') === 'https') {
                $request->server->set('HTTP_X_FORWARDED_PROTO', 'https');
                $request->headers->set('X-Forwarded-Proto', 'https');
            }
        }

        return $next($request);
    }
}
