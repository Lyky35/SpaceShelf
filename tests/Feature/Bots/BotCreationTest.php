<?php

namespace Tests\Feature\Bots;

use Illuminate\Support\Facades\Artisan;
use OGame\Bots\PlanetNameGenerator;
use OGame\Models\Bot;
use OGame\Models\Planet;
use Tests\IsolatedAccountTestCase;

/**
 * Tests for the spaceshelf:bot:create command: bots must come out as real
 * game accounts (planets, tech) tagged with the "bot" role, plus scheduling
 * rows the heartbeat can pick up.
 */
class BotCreationTest extends IsolatedAccountTestCase
{
    /**
     * Assert that creating bots produces bot users with the bot role and a
     * home planet, and that the human account that made it possible stays a
     * non-bot.
     */
    public function testCreateBotsCreatesTaggedAccounts(): void
    {
        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 3]));

        $this->assertSame(3, Bot::count());

        $bots = Bot::all();

        foreach ($bots as $bot) {
            $user = $bot->user;

            $this->assertNotNull($user);
            $this->assertTrue($user->hasRole('bot'));
            $this->assertFalse($user->hasRole('admin'));

            // Full game account: the normal registration pipeline must have
            // placed a home planet for the bot.
            $planetNames = Planet::where('user_id', $user->id)->pluck('name')->all();
            $this->assertNotEmpty($planetNames);

            // Bot planets must not keep the engine's tell-tale defaults and
            // must satisfy the engine's own planet-name validation rules.
            foreach ($planetNames as $planetName) {
                $this->assertNotContains($planetName, ['Homeworld', 'Colony']);
                $this->assertMatchesRegularExpression('/^[a-zA-Z0-9-_ ]{2,20}$/', $planetName);
            }

            $this->assertArrayHasKey($bot->profile, config('bots.personalities'));
            $this->assertNotNull($bot->next_action_at);
            $this->assertTrue($bot->enabled);

            // The bot's behavior class must match its in-game character class.
            $characterClass = $user->getCharacterClassEnum();
            $this->assertNotNull($characterClass);
            $this->assertSame(
                strtolower($characterClass->name),
                $bot->profile,
                sprintf('Bot "%s" has character class %s but plays "%s"', $user->username, $characterClass->getName(), $bot->profile)
            );
        }

        $personality = $bots->firstOrFail()->personality;
        $this->assertArrayHasKey('aggression', $personality);
        $this->assertArrayHasKey('colonisation_bias', $personality);
        $this->assertArrayHasKey('military_share', $personality);
        $this->assertArrayHasKey('defense_bias', $personality);
        $this->assertArrayHasKey('research_drive', $personality);

        // The authenticated (human) test user must not have picked up the bot role.
        $human = auth()->user();
        $this->assertNotNull($human);
        $this->assertFalse($human->hasRole('bot'));
    }

    /**
     * Assert that the bot profile option produces bots that all use the given
     * personality profile instead of a mixed draw.
     */
    public function testCreateBotsRespectsProfileOption(): void
    {
        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 2, '--profile' => 'general']));

        $profiles = Bot::pluck('profile')->all();

        $this->assertSame(['general', 'general'], $profiles);
    }

    /**
     * The collector profile is the bunker identity: its defense bias base
     * doubled from 0.9 to 1.8, so a freshly created collector lands within
     * the ±15% creation jitter of that base. The dynamic strength factor
     * (1 + score / strength_score_scale) keeps scaling the bar on top.
     */
    public function testCollectorDefenseBiasUsesDoubledBase(): void
    {
        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => 'collector']));

        $bot = Bot::orderByDesc('id')->firstOrFail();
        $bias = (float) $bot->personality['defense_bias'];

        $base = (float) config('bots.personalities.collector.defense_bias');
        $this->assertSame(1.8, $base);
        $this->assertGreaterThanOrEqual($base * 0.85, $bias);
        $this->assertLessThanOrEqual($base * 1.15, $bias);
    }

    /**
     * The other two profiles carry the same raised, score-scaled ambition:
     * general 0.5 (modest planetary defense on top of the fleet-first
     * identity) and discoverer 0.8 (fortified colonies). Fresh bots land
     * within the ±15% creation jitter of those bases.
     */
    public function testGeneralAndDiscovererDefenseBiasUsesRaisedBases(): void
    {
        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => 'general']));
        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => 'discoverer']));

        foreach (['general' => 0.5, 'discoverer' => 0.8] as $profile => $expected) {
            $bot = Bot::where('profile', $profile)->orderByDesc('id')->firstOrFail();
            $bias = (float) $bot->personality['defense_bias'];

            $base = (float) config("bots.personalities.$profile.defense_bias");
            $this->assertSame($expected, $base);
            $this->assertGreaterThanOrEqual($base * 0.85, $bias);
            $this->assertLessThanOrEqual($base * 1.15, $bias);
        }
    }

    /**
     * Assert that the planet name generator only ever produces names that pass
     * the engine's planet name validation and are never an engine default.
     */
    public function testPlanetNameGeneratorProducesValidNames(): void
    {
        $generator = resolve(PlanetNameGenerator::class);

        $names = [];
        for ($i = 0; $i < 200; $i++) {
            $name = $generator->generate();

            $this->assertMatchesRegularExpression('/^[a-zA-Z0-9-_ ]{2,20}$/', $name);
            $this->assertNotContains($name, ['Homeworld', 'Colony']);

            $names[] = $name;
        }

        // With such a large pool of candidates the sample should be free of
        // duplicates (the generator avoids collisions with existing planets).
        $this->assertGreaterThan(150, count(array_unique($names)));
    }
}
