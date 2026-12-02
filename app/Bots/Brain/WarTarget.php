<?php

namespace OGame\Bots\Brain;

use OGame\Models\Planet\Coordinate;

/**
 * A candidate foreign planet for the war policy: location, owner metadata and
 * highscore snapshot, resolved once per visit from the planets and highscores
 * tables and already filtered by the policy's protection rules.
 */
final readonly class WarTarget
{
    public function __construct(
        public Coordinate $coordinate,
        public int $userId,
        public bool $isBot,
        public int $generalScore,
        // Fork-original diplomacy: the owner is at war with us (state layer,
        // NOT documented upstream) — such targets are scanned and raided first.
        public bool $war = false,
        // Fork-original farming layer (best-effort, NOT documented upstream):
        // the owner has not logged in for `farm.inactive_days` — same
        // inactivity signal the galaxy grid shows humans — so every fighting
        // profile is keener on them and the score-band floor is waived.
        public bool $inactive = false,
        // Fork-original upward-scouting (best-effort, NOT documented
        // upstream): the owner scores above the loot score band's ceiling
        // but inside the interest cap — scouted anyway, raided only when
        // the battle sim says we can break through, then farmed as loot.
        public bool $upward = false,
    ) {
    }
}
