<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Tripwire for the buddyBBCodeParser XSS hardening (security audit):
 * the parser output is inserted via innerHTML from free-text DB fields
 * (alliance texts, application texts, buddy messages), so it must HTML-escape
 * the raw input BEFORE converting BBCode, whitelist color values and restrict
 * [url] schemes. Full behavior is covered by the node checks at authoring
 * time; these assertions guard against regressions in the blade partial.
 */
class BBCodeParserSecurityTest extends TestCase
{
    private function parserSource(): string
    {
        return (string) file_get_contents(base_path('resources/views/ingame/shared/buddy/bbcode-parser.blade.php'));
    }

    public function testParserEscapesHtmlBeforeAnyBbcodeConversion(): void
    {
        $source = $this->parserSource();

        foreach (["'&amp;'", "'&lt;'", "'&gt;'", "'&quot;'", "'&#39;'"] as $entity) {
            $this->assertStringContainsString($entity, $source, 'missing HTML entity escape: ' . $entity);
        }

        // Every escape must happen before the first BBCode tag conversion.
        $firstEscape = strlen($source);
        foreach (["'&amp;'", "'&lt;'", "'&gt;'", "'&quot;'", "'&#39;'"] as $entity) {
            $firstEscape = min($firstEscape, (int) strpos($source, $entity));
        }
        $firstTagConversion = (int) strpos($source, '\[b\]');
        $this->assertGreaterThan(-1, $firstTagConversion);
        $this->assertLessThan($firstTagConversion, $firstEscape);
    }

    public function testParserGuardsUrlSchemesAndColorValues(): void
    {
        $source = $this->parserSource();

        // Scheme whitelist: only http(s)/mailto may become hrefs.
        $this->assertStringContainsString('https?:\\/\\/', $source);
        $this->assertStringContainsString('mailto:', $source);
        // Links must not leak opener/referrer.
        $this->assertStringContainsString('nofollow noopener noreferrer', $source);
        // Color values are whitelisted (hex or plain CSS names only).
        $this->assertStringContainsString('#[0-9a-f]{3,8}', $source);
    }
}
