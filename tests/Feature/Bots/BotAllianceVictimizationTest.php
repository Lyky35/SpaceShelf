<?php

namespace Tests\Feature\Bots;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use OGame\Bots\BotAllianceService;
use OGame\Models\Alliance;
use OGame\Models\AllianceInvitation;
use OGame\Models\AllianceMember;
use OGame\Models\Bot;
use OGame\Models\FleetMission;
use OGame\Models\Highscore;
use OGame\Models\Planet;
use OGame\Models\User;
use OGame\Services\AllianceService;
use OGame\Services\DiplomacyService;
use Tests\IsolatedAccountTestCase;

/**
 * Victimization alliance founding (fork-original, best-effort — NOT
 * documented upstream): bots hit by an arrived attack/ACS mission from a
 * stronger account inside the configured window band together per attacker
 * and found jointly (or found solo); the resulting pacts recruit non-raiding
 * peers of similar or lower score instead of the enemy-of-enemy pipeline.
 */
class BotAllianceVictimizationTest extends IsolatedAccountTestCase
{
    private const MISSION_TYPE_ATTACK = 1;

    /**
     * Create one full bot account and return its meta row.
     */
    private function createBot(): Bot
    {
        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => 'general']));

        return Bot::query()->orderByDesc('id')->firstOrFail();
    }

    /**
     * Seed the general highscore number for a user.
     */
    private function setScore(int $userId, int $general): void
    {
        $row = Highscore::query()->where('player_id', $userId)->first();

        if ($row === null) {
            Highscore::forceCreate(['player_id' => $userId, 'general' => $general]);

            return;
        }

        $row->general = $general;
        $row->save();
    }

    /**
     * Create a plain account with a home planet and a general score.
     *
     * @return array{0: User, 1: Planet}
     */
    private function createAccount(int $score): array
    {
        $user = User::factory()->create();

        // Empty slot near the test account's home planet; consecutive calls
        // hand out distinct coordinates so several accounts never collide.
        $coordinate = $this->getNearbyEmptyCoordinate();
        $planet = Planet::factory()->create([
            'user_id' => $user->id,
            'galaxy' => $coordinate->galaxy,
            'system' => $coordinate->system,
            'planet' => $coordinate->position,
        ]);

        $this->setScore((int) $user->id, $score);

        return [$user, $planet];
    }

    /**
     * First planet id of a bot account.
     */
    private function botPlanetId(Bot $bot): int
    {
        return (int) Planet::query()->where('user_id', (int) $bot->user_id)->value('id');
    }

    /**
     * Record an attack mission that arrived $arrivalOffset seconds from now
     * (negative = in the past) onto the victim planet.
     */
    private function recordArrivedAttack(int $attackerUserId, int $fromPlanetId, int $victimPlanetId, int $arrivalOffset): void
    {
        $now = (int) Date::now()->timestamp;

        FleetMission::forceCreate([
            'user_id' => $attackerUserId,
            'mission_type' => self::MISSION_TYPE_ATTACK,
            'planet_id_from' => $fromPlanetId,
            'planet_id_to' => $victimPlanetId,
            'time_departure' => $now + $arrivalOffset - 3600,
            'time_arrival' => $now + $arrivalOffset,
            'processed' => 1,
            'canceled' => 0,
            'light_fighter' => 10,
        ]);
    }

    /**
     * Create a victimization-marked bot alliance directly (skips the founding
     * pass) for the invitation/auto-accept tests.
     */
    private function makeVictimizationAlliance(Bot $founderBot): Alliance
    {
        return resolve(AllianceService::class)->createAlliance(
            (int) $founderBot->user_id,
            'VCT' . substr(md5((string) mt_rand()), 0, 5),
            'Victim Pact ' . substr(md5((string) rand()), 0, 6),
            BotAllianceService::FOUNDING_PATH_VICTIMIZATION
        );
    }

    /**
     * Test that a bot hit by a stronger account inside the window founds a
     * victimization alliance on its own.
     */
    public function testStrongerAttackTriggersSoloFounding(): void
    {
        $victim = $this->createBot();
        $this->setScore((int) $victim->user_id, 3000);

        [$attacker, $attackerPlanet] = $this->createAccount(9000);
        $this->recordArrivedAttack(
            (int) $attacker->id,
            (int) $attackerPlanet->id,
            $this->botPlanetId($victim),
            -3600
        );

        config(['bots.alliance.min_found_score' => 1000]);

        $result = resolve(BotAllianceService::class)->runFoundingPass();

        $this->assertSame(1, $result['alliances']);
        $this->assertSame(0, $result['members']);

        $alliance = Alliance::query()->where('founder_user_id', $victim->user_id)->firstOrFail();
        $this->assertSame(BotAllianceService::FOUNDING_PATH_VICTIMIZATION, $alliance->founding_path);
        $this->assertSame(1, AllianceMember::query()->where('alliance_id', $alliance->id)->count());
    }

    /**
     * Test that victims hit by the same stronger attacker found jointly,
     * led by the higher-scoring victim.
     */
    public function testSameStrongAttackerGroupsVictimsJointly(): void
    {
        $victimA = $this->createBot();
        $victimB = $this->createBot();
        $this->setScore((int) $victimA->user_id, 3000);
        $this->setScore((int) $victimB->user_id, 2500);

        [$attacker, $attackerPlanet] = $this->createAccount(9000);

        foreach ([$victimA, $victimB] as $victim) {
            $this->recordArrivedAttack(
                (int) $attacker->id,
                (int) $attackerPlanet->id,
                $this->botPlanetId($victim),
                -3600
            );
        }

        config(['bots.alliance.min_found_score' => 1000]);

        $result = resolve(BotAllianceService::class)->runFoundingPass();

        $this->assertSame(1, $result['alliances']);
        $this->assertSame(1, $result['members']);

        $alliance = Alliance::query()->where('founder_user_id', $victimA->user_id)->firstOrFail();
        $this->assertSame(BotAllianceService::FOUNDING_PATH_VICTIMIZATION, $alliance->founding_path);

        $memberIds = AllianceMember::query()
            ->where('alliance_id', $alliance->id)
            ->pluck('user_id')
            ->map(fn (int|string $id): int => (int) $id)
            ->all();
        sort($memberIds);
        $this->assertSame(
            [(int) $victimA->user_id, (int) $victimB->user_id],
            $memberIds
        );
    }

    /**
     * Test that attacks from weaker or equally strong accounts do not
     * trigger the victimization path ("stronger" is strict).
     */
    public function testWeakerOrEqualAttackerDoesNotTrigger(): void
    {
        $victim = $this->createBot();
        $this->setScore((int) $victim->user_id, 3000);

        [$weak, $weakPlanet] = $this->createAccount(2000);
        $this->recordArrivedAttack((int) $weak->id, (int) $weakPlanet->id, $this->botPlanetId($victim), -3600);

        [$equal, $equalPlanet] = $this->createAccount(3000);
        $this->recordArrivedAttack((int) $equal->id, (int) $equalPlanet->id, $this->botPlanetId($victim), -3600);

        config(['bots.alliance.min_found_score' => 1000]);

        $result = resolve(BotAllianceService::class)->runFoundingPass();

        $this->assertSame(0, $result['alliances']);

        $victimUser = User::find($victim->user_id);
        $this->assertNotNull($victimUser);
        $this->assertNull($victimUser->alliance_id);
    }

    /**
     * Test that attacks outside the configured window are ignored.
     */
    public function testAttackOutsideWindowIgnored(): void
    {
        $victim = $this->createBot();
        $this->setScore((int) $victim->user_id, 3000);

        [$attacker, $attackerPlanet] = $this->createAccount(9000);
        $this->recordArrivedAttack(
            (int) $attacker->id,
            (int) $attackerPlanet->id,
            $this->botPlanetId($victim),
            -8 * 86400
        );

        config(['bots.alliance.min_found_score' => 1000]);

        $result = resolve(BotAllianceService::class)->runFoundingPass();

        $this->assertSame(0, $result['alliances']);
    }

    /**
     * Test that a lone victim founds nothing when allow_solo is off.
     */
    public function testSoloDisabledLeavesVictimUnallied(): void
    {
        $victim = $this->createBot();
        $this->setScore((int) $victim->user_id, 3000);

        [$attacker, $attackerPlanet] = $this->createAccount(9000);
        $this->recordArrivedAttack(
            (int) $attacker->id,
            (int) $attackerPlanet->id,
            $this->botPlanetId($victim),
            -3600
        );

        config([
            'bots.alliance.min_found_score' => 1000,
            'bots.alliance.victimization.allow_solo' => false,
        ]);

        $result = resolve(BotAllianceService::class)->runFoundingPass();

        $this->assertSame(0, $result['alliances']);
    }

    /**
     * Test the victimization invite pool: peers of similar or lower score are
     * invited, while past raiders of the pact, stronger accounts, and accounts
     * below the score floor are not.
     */
    public function testVictimizationInvitePoolExcludesRaidersAndStrongerPeers(): void
    {
        $victim = $this->createBot();
        $this->setScore((int) $victim->user_id, 20000);

        [$attacker, $attackerPlanet] = $this->createAccount(50000);
        $this->recordArrivedAttack(
            (int) $attacker->id,
            (int) $attackerPlanet->id,
            $this->botPlanetId($victim),
            -3600
        );

        config(['bots.alliance.min_found_score' => 1000]);

        $service = resolve(BotAllianceService::class);
        $founding = $service->runFoundingPass();
        $this->assertSame(1, $founding['alliances']);

        $alliance = Alliance::query()->where('founder_user_id', $victim->user_id)->firstOrFail();
        $this->assertSame(BotAllianceService::FOUNDING_PATH_VICTIMIZATION, $alliance->founding_path);

        // Founder scores 20000, floor factor 0.5 -> band [10000, 20000].
        [$peer, $peerPlanet] = $this->createAccount(12000);
        [$raider, $raiderPlanet] = $this->createAccount(15000);
        [$stronger, $strongerPlanet] = $this->createAccount(30000);
        [$belowFloor, $belowFloorPlanet] = $this->createAccount(5000);

        // The raider hit the victim earlier (weaker, so no founding effect) —
        // but that raid locks it out of the invite pool.
        $this->recordArrivedAttack(
            (int) $raider->id,
            (int) $raiderPlanet->id,
            $this->botPlanetId($victim),
            -2 * 86400
        );

        $result = $service->runFoundingPass();

        $this->assertSame(1, $result['invited']);

        $invitedIds = AllianceInvitation::query()
            ->where('alliance_id', $alliance->id)
            ->pluck('user_id')
            ->map(fn (int|string $id): int => (int) $id)
            ->all();
        $this->assertSame([(int) $peer->id], $invitedIds);
    }

    /**
     * Test that a bot invited by a victimization pact auto-accepts on its
     * heartbeat via the join gate (no shared-enemy requirement).
     */
    public function testVictimizationInviteeAutoAcceptsAtHeartbeat(): void
    {
        $founder = $this->createBot();
        $this->setScore((int) $founder->user_id, 20000);
        $alliance = $this->makeVictimizationAlliance($founder);

        $invitee = $this->createBot();
        $this->setScore((int) $invitee->user_id, 12000);

        AllianceInvitation::create([
            'alliance_id' => $alliance->id,
            'user_id' => $invitee->user_id,
            'invited_by_user_id' => $founder->user_id,
            'status' => AllianceInvitation::STATUS_PENDING,
        ]);

        resolve(BotAllianceService::class)->runHeartbeatDuties($invitee);

        $inviteeUser = User::find($invitee->user_id);
        $this->assertNotNull($inviteeUser);
        $this->assertEquals($alliance->id, $inviteeUser->alliance_id);

        $invitation = AllianceInvitation::query()
            ->where('alliance_id', $alliance->id)
            ->firstOrFail();
        $this->assertSame(AllianceInvitation::STATUS_ACCEPTED, $invitation->status);
    }

    /**
     * Test that a bot outscoring the founder does not auto-accept a
     * victimization invite (join gate score bar).
     */
    public function testStrongerBotDoesNotAutoAcceptVictimizationInvite(): void
    {
        $founder = $this->createBot();
        $this->setScore((int) $founder->user_id, 20000);
        $alliance = $this->makeVictimizationAlliance($founder);

        $strongBot = $this->createBot();
        $this->setScore((int) $strongBot->user_id, 30000);

        AllianceInvitation::create([
            'alliance_id' => $alliance->id,
            'user_id' => $strongBot->user_id,
            'invited_by_user_id' => $founder->user_id,
            'status' => AllianceInvitation::STATUS_PENDING,
        ]);

        resolve(BotAllianceService::class)->runHeartbeatDuties($strongBot);

        $strongUser = User::find($strongBot->user_id);
        $this->assertNotNull($strongUser);
        $this->assertNull($strongUser->alliance_id);

        $invitation = AllianceInvitation::query()
            ->where('alliance_id', $alliance->id)
            ->firstOrFail();
        $this->assertSame(AllianceInvitation::STATUS_PENDING, $invitation->status);
    }

    /**
     * Test that being at war with a pact member blocks the victimization
     * auto-accept (join gate war bar).
     */
    public function testWarWithMemberBlocksVictimizationAutoAccept(): void
    {
        $founder = $this->createBot();
        $this->setScore((int) $founder->user_id, 20000);
        $alliance = $this->makeVictimizationAlliance($founder);

        $invitee = $this->createBot();
        $this->setScore((int) $invitee->user_id, 12000);

        resolve(DiplomacyService::class)->declareWar((int) $founder->user_id, (int) $invitee->user_id);

        AllianceInvitation::create([
            'alliance_id' => $alliance->id,
            'user_id' => $invitee->user_id,
            'invited_by_user_id' => $founder->user_id,
            'status' => AllianceInvitation::STATUS_PENDING,
        ]);

        resolve(BotAllianceService::class)->runHeartbeatDuties($invitee);

        $inviteeUser = User::find($invitee->user_id);
        $this->assertNotNull($inviteeUser);
        $this->assertNull($inviteeUser->alliance_id);

        $invitation = AllianceInvitation::query()
            ->where('alliance_id', $alliance->id)
            ->firstOrFail();
        $this->assertSame(AllianceInvitation::STATUS_PENDING, $invitation->status);
    }
}
