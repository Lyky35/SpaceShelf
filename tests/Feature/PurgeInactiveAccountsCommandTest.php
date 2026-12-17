<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Date;
use OGame\Models\AllianceMember;
use OGame\Models\Bot;
use OGame\Models\EspionageReport;
use OGame\Models\Highscore;
use OGame\Models\Message;
use OGame\Models\Planet;
use OGame\Models\Planet\Coordinate;
use OGame\Models\User;
use OGame\Services\AllianceService;
use Tests\TestCase;

/**
 * Inactive-account purge (fork-original, best-effort — NOT documented
 * upstream): non-admin accounts with no login activity for the configured
 * window (35 days by default) are permanently deleted daily. Admins and
 * bot accounts are exempt; founder alliances are handed off, never taken
 * down with the account.
 */
class PurgeInactiveAccountsCommandTest extends TestCase
{
    private const COMMAND = 'spaceshelf:scheduler:purge-inactive-accounts';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Date::parse('2026-12-17 12:00:00'));

        // The User model's created hook makes the FIRST non-Legor account in
        // a database an admin (single-admin bootstrap). Parallel runs hand
        // every worker a near-empty test database, so whichever account a
        // test creates first would silently become admin and escape the
        // purge. Burn that slot with a throwaway account first — it rolls
        // back with the test.
        User::factory()->create();
    }

    protected function tearDown(): void
    {
        $this->travelTo(null);

        parent::tearDown();
    }

    public function testPurgesAccountInactiveForMoreThanTheWindow(): void
    {
        $stale = User::factory()->create([
            'time' => (string) Date::now()->subDays(36)->timestamp,
        ]);
        $active = User::factory()->create();

        $this->createPlanetFor($stale);
        $this->createInboxMessage($stale);

        // @phpstan-ignore-next-line
        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertDatabaseMissing('users', ['id' => $stale->id]);
        $this->assertDatabaseMissing('planets', ['user_id' => $stale->id]);
        $this->assertDatabaseMissing('messages', ['user_id' => $stale->id]);
        $this->assertDatabaseHas('users', ['id' => $active->id]);
    }

    public function testKeepsAccountsInsideTheWindow(): void
    {
        // Boundary: activity exactly at the cutoff survives; one second
        // earlier is already outside the window.
        $justInside = User::factory()->create([
            'time' => (string) Date::now()->subDays(35)->addSecond()->timestamp,
        ]);
        $justOutside = User::factory()->create([
            'time' => (string) Date::now()->subDays(35)->subSecond()->timestamp,
        ]);

        // @phpstan-ignore-next-line
        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertDatabaseHas('users', ['id' => $justInside->id]);
        $this->assertDatabaseMissing('users', ['id' => $justOutside->id]);
    }

    public function testPurgesNeverLoggedInAccountByRegistrationDate(): void
    {
        $staleNull = User::factory()->create([
            'time' => null,
            'created_at' => Date::now()->subDays(40),
        ]);
        $staleEmpty = User::factory()->create([
            'time' => '',
            'created_at' => Date::now()->subDays(36),
        ]);
        $freshNeverActive = User::factory()->create([
            'time' => null,
            'created_at' => Date::now()->subDays(10),
        ]);

        // @phpstan-ignore-next-line
        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertDatabaseMissing('users', ['id' => $staleNull->id]);
        $this->assertDatabaseMissing('users', ['id' => $staleEmpty->id]);
        $this->assertDatabaseHas('users', ['id' => $freshNeverActive->id]);
    }

    public function testKeepsAdminAccount(): void
    {
        $admin = User::factory()->create([
            'time' => (string) Date::now()->subDays(40)->timestamp,
        ]);
        $admin->assignRole('admin');

        // @phpstan-ignore-next-line
        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertDatabaseHas('users', ['id' => $admin->id]);
    }

    public function testKeepsBotAccountWithStaleTime(): void
    {
        // Bots never load the game UI and their lifecycle is owned by
        // BotPopulation — a stale web timestamp must not purge them.
        $botUser = User::factory()->create([
            'time' => (string) Date::now()->subDays(40)->timestamp,
        ]);
        Bot::create([
            'user_id' => $botUser->id,
            'profile' => 'general',
            'personality' => '{}',
            'total_ticks' => 0,
        ]);

        // @phpstan-ignore-next-line
        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertDatabaseHas('users', ['id' => $botUser->id]);
        $this->assertDatabaseHas('bots', ['user_id' => $botUser->id]);
    }

    public function testHandsOffFounderAllianceToBestMember(): void
    {
        $founder = User::factory()->create([
            'time' => (string) Date::now()->subDays(40)->timestamp,
        ]);
        $member = User::factory()->create();

        $alliance = resolve(AllianceService::class)->createAlliance((int) $founder->id, 'PURGE', 'Purge Realm');

        Highscore::forceCreate(['player_id' => $member->id, 'general' => 5000, 'military' => 0]);
        AllianceMember::create([
            'alliance_id' => $alliance->id,
            'user_id' => $member->id,
            'rank_id' => null,
            'joined_at' => now(),
        ]);
        $member->alliance_id = $alliance->id;
        $member->save();

        // @phpstan-ignore-next-line
        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertDatabaseMissing('users', ['id' => $founder->id]);
        $this->assertDatabaseHas('alliances', [
            'id' => $alliance->id,
            'founder_user_id' => $member->id,
        ]);
    }

    public function testDisbandsFounderAllianceWhenFounderStandsAlone(): void
    {
        $founder = User::factory()->create([
            'time' => (string) Date::now()->subDays(40)->timestamp,
        ]);

        $alliance = resolve(AllianceService::class)->createAlliance((int) $founder->id, 'SOLO', 'Solo Realm');

        // @phpstan-ignore-next-line
        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertDatabaseMissing('users', ['id' => $founder->id]);
        $this->assertDatabaseMissing('alliances', ['id' => $alliance->id]);
    }

    public function testPurgesAccountWithEspionageReportsAboutIt(): void
    {
        // Espionage reports ABOUT the account pin its user with a RESTRICT
        // foreign key; the purge must close that gap instead of failing.
        $stale = User::factory()->create([
            'time' => (string) Date::now()->subDays(40)->timestamp,
        ]);

        $report = EspionageReport::forceCreate([
            'planet_galaxy' => 1,
            'planet_system' => 2,
            'planet_position' => 3,
            'planet_type' => 1,
            'planet_user_id' => $stale->id,
            'player_info' => '{}',
            'resources' => '{}',
        ]);

        // @phpstan-ignore-next-line
        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->assertDatabaseMissing('users', ['id' => $stale->id]);
        $this->assertDatabaseMissing('espionage_reports', ['id' => $report->id]);
    }

    private function createPlanetFor(User $user): Planet
    {
        $anchor = new Coordinate(
            1 + ($user->id % 9),
            1 + ($user->id % 499),
            1 + ($user->id % 15)
        );
        $coordinate = $this->getSafeEmptyCoordinate($anchor, 1, 15);

        return Planet::factory()->create([
            'user_id' => $user->id,
            'galaxy' => $coordinate->galaxy,
            'system' => $coordinate->system,
            'planet' => $coordinate->position,
        ]);
    }

    private function createInboxMessage(User $user): Message
    {
        $message = new Message();
        $message->user_id = $user->id;
        $message->key = 'welcome_message';
        $message->subject = 'Test message';
        $message->body = 'Test body';
        $message->params = [];
        $message->viewed = 0;
        $message->created_at = Date::now();
        $message->updated_at = Date::now();
        $message->save();

        return $message;
    }
}
