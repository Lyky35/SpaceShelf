<?php

namespace Tests\Feature;

use Exception;
use Illuminate\Support\Facades\Date;
use OGame\Models\Alliance;
use OGame\Models\AllianceMember;
use OGame\Models\DiplomacyState;
use OGame\Models\User;
use OGame\Services\AllianceService;
use OGame\Services\DiplomacyService;
use Tests\IsolatedAccountTestCase;

/**
 * Tests for the fork-original diplomacy state layer (neutral/war between
 * account pairs). Best-effort design, NOT a documented vanilla mechanic.
 */
class DiplomacyServiceTest extends IsolatedAccountTestCase
{
    private function diplomacyService(): DiplomacyService
    {
        return resolve(DiplomacyService::class);
    }

    /**
     * Test that unknown pairs default to neutral.
     */
    public function testDefaultsToNeutral(): void
    {
        $other = User::factory()->create();

        $this->assertEquals(
            DiplomacyService::STATUS_NEUTRAL,
            $this->diplomacyService()->statusFor($this->currentUserId, $other->id)
        );
        $this->assertFalse($this->diplomacyService()->atWar($this->currentUserId, $other->id));
    }

    /**
     * Test that declaring war sets state, expiry and declarer.
     */
    public function testDeclareWarSetsWarStateAndExpiry(): void
    {
        $other = User::factory()->create();

        $row = $this->diplomacyService()->declareWar($this->currentUserId, $other->id);

        $this->assertEquals(DiplomacyState::STATE_WAR, $row->state);
        $this->assertEquals($this->currentUserId, $row->declared_by_user_id);
        $this->assertNotNull($row->war_expires_at);
        $this->assertEquals(Date::now()->addDays(7)->timestamp, $row->war_expires_at->timestamp);

        $this->assertEquals(
            DiplomacyService::STATUS_WAR,
            $this->diplomacyService()->statusFor($this->currentUserId, $other->id)
        );
        $this->assertTrue($this->diplomacyService()->atWar($this->currentUserId, $other->id));
    }

    /**
     * Test that both query orders hit the same canonical row.
     */
    public function testPairIsCanonicalRegardlessOfOrder(): void
    {
        $other = User::factory()->create();

        $row = $this->diplomacyService()->declareWar($this->currentUserId, $other->id);

        $this->assertLessThan($row->user_b_id, $row->user_a_id);
        $this->assertEquals(1, DiplomacyState::count());

        // Reverse order must report the same state without creating a second row.
        $this->assertTrue($this->diplomacyService()->atWar($other->id, $this->currentUserId));
        $this->assertEquals(1, DiplomacyState::count());
    }

    /**
     * Test that re-declaring during an active war does not extend the
     * locked war window.
     */
    public function testReDeclareKeepsOriginalExpiry(): void
    {
        $other = User::factory()->create();

        $first = $this->diplomacyService()->declareWar($this->currentUserId, $other->id);
        $second = $this->diplomacyService()->declareWar($other->id, $this->currentUserId);

        $this->assertEquals($first->id, $second->id);
        $this->assertEquals($first->war_expires_at, $second->war_expires_at);
        $this->assertEquals($this->currentUserId, $second->declared_by_user_id);
    }

    /**
     * Test that alliance members can never hold a personal war state.
     */
    public function testSameAlliancePairCannotDeclareWar(): void
    {
        $ally = $this->createUser();

        $allianceService = resolve(AllianceService::class);
        $alliance = $allianceService->createAlliance($this->currentUserId, 'DIP' . rand(1000, 9999), 'Diplomacy Test Alliance');
        AllianceMember::create(['alliance_id' => $alliance->id, 'user_id' => $ally->id]);
        $ally->alliance_id = $alliance->id;
        $ally->save();

        $this->expectException(Exception::class);
        $this->diplomacyService()->declareWar($this->currentUserId, $ally->id);
    }

    /**
     * Test that alliance mates short-circuit to part_of_alliance even if a
     * raw war row somehow exists for the pair.
     */
    public function testAllianceMatesShortCircuitStatus(): void
    {
        $ally = $this->createUser();
        $alliance = Alliance::create([
            'alliance_tag' => 'SHO' . rand(1000, 9999),
            'alliance_name' => 'Short Circuit Alliance',
            'founder_user_id' => $this->currentUserId,
        ]);
        $me = User::find($this->currentUserId);
        $this->assertNotNull($me);
        $me->alliance_id = $alliance->id;
        $me->save();
        $ally->alliance_id = $alliance->id;
        $ally->save();

        // Seed a raw war row directly, bypassing service guards.
        [$a, $b] = DiplomacyState::pairOf($this->currentUserId, $ally->id);
        DiplomacyState::create([
            'user_a_id' => $a,
            'user_b_id' => $b,
            'state' => DiplomacyState::STATE_WAR,
            'war_expires_at' => Date::now()->addDays(7),
        ]);

        $this->assertEquals(
            DiplomacyService::STATUS_PART_OF_ALLIANCE,
            $this->diplomacyService()->statusFor($this->currentUserId, $ally->id)
        );
    }

    /**
     * Test that an overdue war reads as neutral even before the scheduler runs.
     */
    public function testExpiredWarReadsAsNeutral(): void
    {
        $other = User::factory()->create();
        $row = $this->diplomacyService()->declareWar($this->currentUserId, $other->id);
        $row->war_expires_at = Date::now()->subMinute();
        $row->save();

        $this->assertEquals(
            DiplomacyService::STATUS_NEUTRAL,
            $this->diplomacyService()->statusFor($this->currentUserId, $other->id)
        );
    }

    /**
     * Test the scheduler command resets expired wars to neutral.
     */
    public function testExpireCommandResetsExpiredWars(): void
    {
        $other = User::factory()->create();
        $row = $this->diplomacyService()->declareWar($this->currentUserId, $other->id);
        $row->war_expires_at = Date::now()->subMinute();
        $row->save();

        // Fresh service instance so the request-level cache can't mask the reset.
        $this->artisan('spaceshelf:scheduler:expire-diplomacy-wars');

        $fresh = DiplomacyState::find($row->id);
        $this->assertNotNull($fresh);
        $this->assertEquals(DiplomacyState::STATE_NEUTRAL, $fresh->state);
        $this->assertNull($fresh->war_expires_at);
        $this->assertNull($fresh->declared_by_user_id);
    }

    /**
     * Test that the expiry scheduler leaves active wars untouched.
     */
    public function testExpireCommandKeepsActiveWars(): void
    {
        $other = User::factory()->create();
        $this->diplomacyService()->declareWar($this->currentUserId, $other->id);

        $this->artisan('spaceshelf:scheduler:expire-diplomacy-wars');

        $this->assertTrue(resolve(DiplomacyService::class)->atWar($this->currentUserId, $other->id));
    }

    /**
     * Test warPartnerIds returns current war partners on both sides of the
     * canonical pair ordering.
     */
    public function testWarPartnerIds(): void
    {
        $lower = $this->createUser();
        $higher = $this->createUser();

        $this->diplomacyService()->declareWar($this->currentUserId, $lower->id);
        $this->diplomacyService()->declareWar($higher->id, $this->currentUserId);

        $partners = $this->diplomacyService()->warPartnerIds($this->currentUserId);
        sort($partners);
        $expected = [$lower->id, $higher->id];
        sort($expected);

        $this->assertEquals($expected, $partners);
    }
}
