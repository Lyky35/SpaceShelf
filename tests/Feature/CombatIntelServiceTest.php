<?php

namespace Tests\Feature;

use OGame\Models\BattleReport;
use OGame\Models\Bot;
use OGame\Models\Enums\PlanetType;
use OGame\Models\EspionageReport;
use OGame\Models\Message;
use OGame\Models\Planet;
use OGame\Models\User;
use OGame\Services\CombatIntelService;
use Tests\IsolatedAccountTestCase;

/**
 * Combat-derived intel (fork-original, best-effort, NOT documented
 * upstream). A bot folds the force it faced in a battle into its own failed
 * espionage reports, so the next raid decision fights an honest picture
 * instead of attacking blind.
 */
class CombatIntelServiceTest extends IsolatedAccountTestCase
{
    /**
     * A plain account driven by a bot.
     */
    private function makeBotUser(): User
    {
        $user = $this->createUser();
        Bot::create([
            'user_id' => $user->id,
            'profile' => 'general',
            'personality' => [],
        ]);

        return $user;
    }

    /**
     * A shallow spy report: the probe never revealed the fleet or the
     * batteries (both NULL), delivered to the given user.
     */
    private function makeShallowSpyReport(int $userId, int $galaxy, int $system, int $position, array|null $ships = null, array|null $defense = null): EspionageReport
    {
        $report = EspionageReport::forceCreate([
            'planet_galaxy' => $galaxy,
            'planet_system' => $system,
            'planet_position' => $position,
            'planet_type' => PlanetType::Planet->value,
            'planet_user_id' => $userId,
            'resources' => ['metal' => 0, 'crystal' => 0, 'deuterium' => 0, 'energy' => 0],
            'ships' => $ships,
            'defense' => $defense,
            'player_info' => [],
        ]);

        Message::forceCreate([
            'user_id' => $userId,
            'key' => 'espionage_report',
            'espionage_report_id' => $report->id,
        ]);

        return $report;
    }

    /**
     * A battle report shaped exactly like the attack mission writes it:
     * aggregate `units` blocks per side plus the per-round log.
     */
    private function makeBattleReport(
        int $attackerUserId,
        int $defenderUserId,
        int $galaxy,
        int $system,
        int $position,
        int $attackerPlanetId,
        array $attackerUnits,
        array $defenderUnits,
        array $rounds,
    ): BattleReport {
        return BattleReport::forceCreate([
            'planet_galaxy' => $galaxy,
            'planet_system' => $system,
            'planet_position' => $position,
            'planet_type' => PlanetType::Planet->value,
            'planet_user_id' => $defenderUserId,
            'attacker' => [
                'player_id' => $attackerUserId,
                'units' => $attackerUnits,
                'planet_id' => $attackerPlanetId,
                'resource_loss' => 0,
            ],
            'defender' => [
                'player_id' => $defenderUserId,
                'units' => $defenderUnits,
                'resource_loss' => 0,
            ],
            'rounds' => $rounds,
            'debris' => ['metal' => 0, 'crystal' => 0, 'deuterium' => 0],
        ]);
    }

    public function testAttackerBotLearnsTheDefenderFleetAndBatteries(): void
    {
        $attacker = $this->makeBotUser();
        $defender = $this->createUser();

        // A shallow probe saw nothing: ships and defense both NULL.
        $spy = $this->makeShallowSpyReport((int) $attacker->id, 1, 100, 5);

        $battle = $this->makeBattleReport(
            (int) $attacker->id,
            (int) $defender->id,
            1,
            100,
            5,
            $this->currentPlanetId,
            ['light_fighter' => 16, 'large_cargo' => 3, 'recycler' => 1],
            ['light_fighter' => 252, 'solar_satellite' => 55],
            [
                [
                    'defender_ships' => ['light_laser' => 60, 'rocket_launcher' => 550, 'solar_satellite' => 55],
                    'defender_losses_in_this_round' => [],
                ],
            ],
        );

        resolve(CombatIntelService::class)->learnFromBattle((int) $battle->id);

        $spy->refresh();
        $this->assertSame(
            ['light_fighter' => 252, 'solar_satellite' => 55],
            $spy->ships,
            'The attacking bot learns the defending fleet from the combat report.',
        );
        $this->assertSame(
            ['light_laser' => 60, 'rocket_launcher' => 550],
            $spy->defense,
            'The wall the bot walked into is reconstructed from the round log (civil ships excluded).',
        );
    }

    public function testDefenderBotLearnsTheAttackingFleet(): void
    {
        $attacker = $this->createUser();
        $defender = $this->makeBotUser();

        // The attacker's home world — the coordinate the defender's bot
        // looks up when it learns the attacking force.
        $home = Planet::factory()->create([
            'user_id' => (int) $attacker->id,
            'galaxy' => 1,
            'system' => 200,
            'planet' => 3,
        ]);

        // The bot's shallow spy report on the attacker's home world.
        $spy = $this->makeShallowSpyReport((int) $defender->id, 1, 200, 3);

        $battle = $this->makeBattleReport(
            (int) $attacker->id,
            (int) $defender->id,
            1,
            100,
            5,
            (int) $home->id,
            ['light_fighter' => 16],
            ['light_fighter' => 252],
            [],
        );

        resolve(CombatIntelService::class)->learnFromBattle((int) $battle->id);

        $spy->refresh();
        $this->assertSame(
            ['light_fighter' => 16],
            $spy->ships,
            'The defending bot learns the attacking fleet at the attacker\'s home world.',
        );
        $this->assertNull(
            $spy->defense,
            'The battle never shows the attacker\'s home batteries, so defense stays unrevealed.',
        );
    }

    public function testHumanAttackerDoesNotBackfill(): void
    {
        $attacker = $this->createUser();
        $defender = $this->createUser();

        $spy = $this->makeShallowSpyReport((int) $attacker->id, 1, 100, 5);

        $battle = $this->makeBattleReport(
            (int) $attacker->id,
            (int) $defender->id,
            1,
            100,
            5,
            $this->currentPlanetId,
            ['light_fighter' => 16],
            ['light_fighter' => 252],
            [['defender_ships' => ['rocket_launcher' => 550], 'defender_losses_in_this_round' => []]],
        );

        resolve(CombatIntelService::class)->learnFromBattle((int) $battle->id);

        $spy->refresh();
        $this->assertNull($spy->ships, 'A human reads the report themselves — no backfill.');
        $this->assertNull($spy->defense);
    }

    public function testRevealedFieldsAreNotOverwritten(): void
    {
        $attacker = $this->makeBotUser();
        $defender = $this->createUser();

        // A deep report already revealed the fleet AND the batteries.
        $spy = $this->makeShallowSpyReport(
            (int) $attacker->id,
            1,
            100,
            5,
            ['light_fighter' => 100],
            ['rocket_launcher' => 200],
        );

        $battle = $this->makeBattleReport(
            (int) $attacker->id,
            (int) $defender->id,
            1,
            100,
            5,
            $this->currentPlanetId,
            ['light_fighter' => 16],
            ['light_fighter' => 252, 'battle_ship' => 5],
            [['defender_ships' => ['rocket_launcher' => 550], 'defender_losses_in_this_round' => []]],
        );

        resolve(CombatIntelService::class)->learnFromBattle((int) $battle->id);

        $spy->refresh();
        $this->assertSame(['light_fighter' => 100], $spy->ships, 'Revealed ships are never overwritten.');
        $this->assertSame(['rocket_launcher' => 200], $spy->defense, 'Revealed defense is never overwritten.');
    }

    public function testDefenseReconstructionRestoresTheStartingCount(): void
    {
        $attacker = $this->makeBotUser();
        $defender = $this->createUser();

        $spy = $this->makeShallowSpyReport((int) $attacker->id, 1, 100, 5);

        // Round 0: 500 rocket launchers survived, 50 died in that round.
        // Round 1 shows the survivors continuing to shrink — but the starting
        // count is restored from round 0 alone (500 + 50 = 550); later rounds
        // must not double-count.
        $battle = $this->makeBattleReport(
            (int) $attacker->id,
            (int) $defender->id,
            1,
            100,
            5,
            $this->currentPlanetId,
            ['light_fighter' => 16],
            ['light_fighter' => 252],
            [
                ['defender_ships' => ['rocket_launcher' => 500], 'defender_losses_in_this_round' => ['rocket_launcher' => 50]],
                ['defender_ships' => ['rocket_launcher' => 450], 'defender_losses_in_this_round' => ['rocket_launcher' => 50]],
            ],
        );

        resolve(CombatIntelService::class)->learnFromBattle((int) $battle->id);

        $spy->refresh();
        $this->assertSame(
            ['rocket_launcher' => 550],
            $spy->defense,
            'First-round survivors plus first-round losses reconstruct the starting batteries.',
        );
    }
}
