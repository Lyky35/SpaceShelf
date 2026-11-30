<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Baseline browser hardening headers (fork-original SecurityHeaders
 * middleware) must be present on every response.
 */
class SecurityHeadersTest extends TestCase
{
    public function testHardeningHeadersOnPublicPage(): void
    {
        $response = $this->get('/login');
        $response->assertStatus(200);

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');

        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("frame-ancestors 'self'", $csp);
        $this->assertStringContainsString("form-action 'self'", $csp);
        $this->assertStringContainsString("base-uri 'self'", $csp);
        $this->assertStringContainsString("object-src 'none'", $csp);
        $this->assertStringContainsString("default-src 'self'", $csp);
        // Legacy eventbox timers/progress bars run through eval(): the
        // policy must keep allowing inline eval or the countdowns die.
        $this->assertStringContainsString("script-src 'self' 'unsafe-inline' 'unsafe-eval'", $csp);
    }

    public function testHstsOnlyOnSecureServedResponses(): void
    {
        $plain = $this->get('/login');
        $plain->assertStatus(200);
        $this->assertNull($plain->headers->get('Strict-Transport-Security'));

        // https served (trusted proxy): HSTS appears.
        $secure = $this->get('/login', ['X-Forwarded-Proto' => 'https']);
        $secure->assertStatus(200);
        $this->assertSame('max-age=31536000', $secure->headers->get('Strict-Transport-Security'));
    }
}
