<?php

namespace OGame\Bots;

use Exception;
use OGame\Models\Alliance;

/**
 * Invents space-themed names for bot-founded alliances (fork-original,
 * best-effort — NOT documented upstream).
 *
 * Names are built as "Prefix Suffix" from the word lists in
 * `config/bots.php` (e.g. "Void Nebula"); the tag is a six-letter
 * distillation of both words with a numeric fallback on collisions. The
 * rank ladder reuses the suffix so all three ranks read as one family
 * ("Nebula Command" / "Nebula Officers" / "Nebula Recruits").
 *
 * Uses mt_rand() so a seeded run (mt_srand) is deterministic for tests.
 */
final class AllianceNameGenerator
{
    /**
     * Maximum tag-uniqueness attempts before giving up on the draw.
     */
    private const MAX_TAG_ATTEMPTS = 20;

    /**
     * Fallback word lists in case the config block is emptied.
     *
     * @var array<int, string>
     */
    private const FALLBACK_PREFIXES = ['Nova', 'Void', 'Star'];

    /**
     * @var array<int, string>
     */
    private const FALLBACK_SUFFIXES = ['Nebula', 'Prime', 'Pact'];

    /**
     * Draw a unique alliance tag + name pair that no existing alliance uses.
     *
     * @return array{tag: string, name: string}
     * @throws Exception when no unique tag can be produced
     */
    public function generate(): array
    {
        $prefix = $this->pick('bots.alliance.name_prefixes', self::FALLBACK_PREFIXES);
        $suffix = $this->pick('bots.alliance.name_suffixes', self::FALLBACK_SUFFIXES);

        $name = $prefix . ' ' . $suffix;
        $baseTag = strtoupper(substr($prefix, 0, 3) . substr($suffix, 0, 3));

        for ($attempt = 0; $attempt < self::MAX_TAG_ATTEMPTS; $attempt++) {
            $tag = $attempt === 0 ? $baseTag : $baseTag . $attempt;

            if (!Alliance::where('alliance_tag', $tag)->exists()) {
                return ['tag' => $tag, 'name' => $name];
            }
        }

        throw new Exception('Unable to generate a unique bot alliance tag');
    }

    /**
     * Rank ladder names sharing the alliance's suffix word, strongest first.
     *
     * @param string $suffix The suffix word from the generated alliance name.
     * @return array{0: string, 1: string, 2: string}
     */
    public function rankNames(string $suffix): array
    {
        $titles = config('bots.alliance.rank_titles');
        if (!is_array($titles) || count($titles) < 3) {
            $titles = ['Command', 'Officers', 'Recruits'];
        }

        return [
            $suffix . ' ' . $titles[0],
            $suffix . ' ' . $titles[1],
            $suffix . ' ' . $titles[2],
        ];
    }

    /**
     * Pick one word from a config word list (mt_rand keeps runs seedable).
     *
     * @param string $configKey
     * @param array<int, string> $fallback
     * @return string
     */
    private function pick(string $configKey, array $fallback): string
    {
        $list = config($configKey);
        if (!is_array($list) || $list === []) {
            $list = $fallback;
        }

        return (string) $list[mt_rand(0, count($list) - 1)];
    }
}
