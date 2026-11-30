<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\URL;
use Tests\IsolatedAccountTestCase;

/**
 * Scheme parity: every absolute URL the app renders must follow the scheme
 * the site is actually served with. An https-served page (including behind a
 * TLS-terminating proxy, whose X-Forwarded-Proto header is trusted via the
 * TRUSTED_PROXIES setup in bootstrap/app.php) must never leak http URLs
 * (mixed content), and an http-served page must stay fully http.
 */
class SchemeHandlingTest extends IsolatedAccountTestCase
{
    /**
     * The overview layout renders absolute route URLs (chat endpoints) which
     * are the easiest place to observe the effective generation scheme.
     */
    private function chatUrlFromOverview(string|null $forwardedProto = null, array $extraHeaders = []): string
    {
        $headers = $forwardedProto === null ? [] : ['X-Forwarded-Proto' => $forwardedProto];
        $response = $this->get('/overview', array_merge($headers, $extraHeaders));
        $response->assertStatus(200);

        $html = (string) $response->getContent();
        if (preg_match('/var chatUrl = "([^"]+)"/', $html, $m) === 1) {
            return $m[1];
        }

        $this->fail('chatUrl not found in overview layout output');
    }

    /**
     * The test client builds its requests through url(), so the effective
     * request host is the APP_URL host. Derive it instead of hardcoding a
     * deployment-specific value.
     */
    private function expectedHost(): string
    {
        return (string) preg_replace('#^https?://#', '', rtrim((string) (config('app.url') ?: 'localhost'), '/'));
    }

    /**
     * Plain http request: generated absolute URLs must stay on http.
     */
    public function testHttpServedPageGeneratesHttpUrls(): void
    {
        $this->assertSame('http://'.$this->expectedHost().'/chat/send', $this->chatUrlFromOverview());
    }

    /**
     * Request arriving as http but with a trusted X-Forwarded-Proto: https
     * header (TLS-terminating reverse proxy): the whole page must flip to
     * https, otherwise the browser blocks insecure content.
     */
    public function testForwardedProtoHttpsGeneratesHttpsUrls(): void
    {
        $this->assertSame('https://'.$this->expectedHost().'/chat/send', $this->chatUrlFromOverview('https'));
    }

    /**
     * An explicit REVERB_SCHEME (broadcasting connection option) is rendered
     * verbatim so deployments can pin the websocket scheme...
     */
    public function testExplicitReverbSchemeIsRendered(): void
    {
        config(['broadcasting.connections.reverb.options.scheme' => 'https']);

        $html = (string) $this->get('/overview')->getContent();
        $this->assertStringContainsString('var reverbScheme = "https"', $html);
    }

    /**
     * ...while an unset REVERB_SCHEME renders an empty value, which echo.js
     * interprets as "follow the page scheme" (https page -> wss).
     */
    public function testUnsetReverbSchemeFallsBackToPageScheme(): void
    {
        config(['broadcasting.connections.reverb.options.scheme' => null]);

        $html = (string) $this->get('/overview')->getContent();
        $this->assertStringContainsString('var reverbScheme = ""', $html);
    }

    /**
     * An intermediate nginx hop may overwrite X-Forwarded-Proto with its own
     * http scheme, clobbering Cloudflare's https. The CloudflareForwardedProto
     * middleware must restore the scheme from the surviving Cf-Visitor header.
     */
    public function testCloudflareVisitorRestoresStompedForwardedProto(): void
    {
        $headers = [
            'Cf-Visitor' => '{"scheme":"https"}',
            'Cf-Connecting-Ip' => '66.11.102.13',
        ];

        $this->assertSame(
            'https://'.$this->expectedHost().'/chat/send',
            $this->chatUrlFromOverview('http', $headers)
        );
    }

    /**
     * FORCE_HTTPS=true pins https regardless of the incoming request scheme
     * (the opt-in override replacing the old blanket production forcing).
     */
    public function testForcedHttpsPinsGeneratedUrls(): void
    {
        URL::forceScheme('https');

        $this->assertSame('https://'.$this->expectedHost().'/chat/send', $this->chatUrlFromOverview());
    }
}
