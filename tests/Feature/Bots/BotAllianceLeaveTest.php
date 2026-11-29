<?php

namespace Tests\Feature\Bots;

use Illuminate\Support\Facades\Artisan;
use OGame\Bots\BotAllianceService;
use OGame\Models\Alliance;
use OGame\Models\AllianceMember;
use OGame\Models\Bot;
use OGame\Models\Highscore;
use OGame\Models\User;
use OGame\Services\AllianceService;
use Tests\IsolatedAccountTestCase;

/**
 * D-9 bot alliance leaving rule (docs/DIPLOMACY-PLAN.md, fork-original
 * best-effort — NOT documented upstream): non-founder members of a
 * bot-founded alliance outside the top-ranked core roll a small weekly
 * chance to quit on their heartbeat. mt_srand pins the dice in tests.
 */
class BotAllianceLeaveTest extends IsolatedAccountTestCase
{
    /**
     * mt_srand seed whose first mt_rand(1,100) lands at or below the
     * leave chance threshold (verified for PHP 8.6's mt_rand).
     */
    private const FIRE_SEED = 18;

    /**
     * mt_srand seed whose first mt_rand(1,100) lands above the threshold.
     */
    private const SKIP_SEED = 1;

    /**
     * Create one full bot account and return its meta row.
     */
    private function createBot(): Bot
    {
        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => 'general']));

        return Bot::query()->orderByDesc('id')->firstOrFail();
    }

    /**
     * Seed general highscore numbers for a user.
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
     * Build a bot alliance: founder bot (score 500), five high-score plain
     * members, and the given subject bot (score 10) as the lowest-ranked
     * seventh member — outside the protected top six. Returns the alliance.
     */
    private function makeEightMemberBotAlliance(Bot $founderBot, Bot $subject): Alliance
    {
        $alliance = resolve(AllianceService::class)->createAlliance(
            (int) $founderBot->user_id,
            'LVE' . substr(md5((string) mt_rand()), 0, 5),
            'Leave Realm ' . substr(md5((string) rand()), 0, 6)
        );

        $this->setScore((int) $founderBot->user_id, 500);
        $this->setScore((int) $subject->user_id, 10);

        foreach ([900, 800, 700, 600, 550] as $score) {
            $member = User::factory()->create();
            $this->setScore($member->id, $score);
            AllianceMember::create([
                'alliance_id' => $alliance->id,
                'user_id' => $member->id,
                'rank_id' => null,
                'joined_at' => now(),
            ]);
            $member->alliance_id = $alliance->id;
            $member->save();
        }

        AllianceMember::create([
            'alliance_id' => $alliance->id,
            'user_id' => $subject->user_id,
            'rank_id' => null,
            'joined_at' => now(),
        ]);
        $subjectUser = User::find($subject->user_id);
        if ($subjectUser !== null) {
            $subjectUser->alliance_id = $alliance->id;
            $subjectUser->save();
        }

        return $alliance;
    }

    /**
     * Test: a seeded fire roll makes an outside-top-6 member leave, with
     * the leave cooldown set and the dice clock advanced.
     */
    public function testLeaveRollFires(): void
    {
        $founder = $this->createBot();
        $subject = $this->createBot();
        $alliance = $this->makeEightMemberBotAlliance($founder, $subject);

        mt_srand(self::FIRE_SEED);
        resolve(BotAllianceService::class)->runHeartbeatDuties($subject);

        $subjectUser = User::find($subject->user_id);
        $this->assertNotNull($subjectUser);
        $this->assertNull($subjectUser->alliance_id, 'The rolled bot must have left the alliance.');
        $this->assertNotNull($subjectUser->alliance_left_at, 'The normal leave cooldown must apply.');

        $this->assertNull(
            AllianceMember::query()->where('alliance_id', $alliance->id)->where('user_id', $subject->user_id)->first()
        );

        $subject->refresh();
        $this->assertNotNull($subject->last_alliance_leave_roll_at, 'The dice clock must advance even on leave.');
    }

    /**
     * Test: a seeded skip roll keeps the member but advances the dice clock.
     */
    public function testLeaveRollSkips(): void
    {
        $founder = $this->createBot();
        $subject = $this->createBot();
        $alliance = $this->makeEightMemberBotAlliance($founder, $subject);

        mt_srand(self::SKIP_SEED);
        resolve(BotAllianceService::class)->runHeartbeatDuties($subject);

        $this->assertNotNull(
            AllianceMember::query()->where('alliance_id', $alliance->id)->where('user_id', $subject->user_id)->first(),
            'A skipped roll must keep the member in place.'
        );

        $subject->refresh();
        $this->assertNotNull($subject->last_alliance_leave_roll_at);
    }

    /**
     * Test: members inside the top-6 by general score are exempt — no roll
     * at all (the dice clock stays untouched).
     */
    public function testTopSixExempt(): void
    {
        $founder = $this->createBot();
        $subject = $this->createBot();
        $alliance = $this->makeEightMemberBotAlliance($founder, $subject);

        // Elevate the subject above the founder: position 5 of 8.
        $this->setScore((int) $subject->user_id, 520);

        mt_srand(self::FIRE_SEED);
        resolve(BotAllianceService::class)->runHeartbeatDuties($subject);

        $this->assertNotNull(
            AllianceMember::query()->where('alliance_id', $alliance->id)->where('user_id', $subject->user_id)->first(),
            'Top-ranked members must never roll.'
        );

        $subject->refresh();
        $this->assertNull($subject->last_alliance_leave_roll_at, 'Exempt bots must not advance the dice clock.');
    }

    /**
     * Test: the founder never rolls, whatever the dice show.
     */
    public function testFounderExempt(): void
    {
        $founder = $this->createBot();
        $subject = $this->createBot();
        $alliance = $this->makeEightMemberBotAlliance($founder, $subject);

        // Founder's score would place it outside the top six.
        $this->setScore((int) $founder->user_id, 1);

        mt_srand(self::FIRE_SEED);
        resolve(BotAllianceService::class)->runHeartbeatDuties($founder);

        $this->assertNotNull(
            AllianceMember::query()->where('alliance_id', $alliance->id)->where('user_id', $founder->user_id)->first(),
            'The founder anchors the alliance.'
        );

        $founder->refresh();
        $this->assertNull($founder->last_alliance_leave_roll_at);
    }

    /**
     * Test: a roll younger than the cadence window does not re-roll.
     */
    public function testRollCadenceRespected(): void
    {
        $founder = $this->createBot();
        $subject = $this->createBot();
        $alliance = $this->makeEightMemberBotAlliance($founder, $subject);

        $subject->last_alliance_leave_roll_at = now()->subDays(1);
        $subject->save();

        mt_srand(self::FIRE_SEED);
        resolve(BotAllianceService::class)->runHeartbeatDuties($subject);

        $this->assertNotNull(
            AllianceMember::query()->where('alliance_id', $alliance->id)->where('user_id', $subject->user_id)->first(),
            'A young dice clock must not roll again.'
        );

        $subject->refresh();
        $clock = $subject->last_alliance_leave_roll_at;
        $this->assertNotNull($clock);
        $this->assertEquals(
            now()->subDays(1)->timestamp,
            $clock->timestamp,
            'The dice clock must not advance before the window elapsed.'
        );
    }

    /**
     * Test: an old-enough dice clock rolls again (fires this time).
     */
    public function testRollCadenceElapsedRerolls(): void
    {
        $founder = $this->createBot();
        $subject = $this->createBot();
        $alliance = $this->makeEightMemberBotAlliance($founder, $subject);

        $subject->last_alliance_leave_roll_at = now()->subDays(8);
        $subject->save();

        mt_srand(self::FIRE_SEED);
        resolve(BotAllianceService::class)->runHeartbeatDuties($subject);

        $this->assertNull(
            AllianceMember::query()->where('alliance_id', $alliance->id)->where('user_id', $subject->user_id)->first(),
            'An elapsed dice clock must roll again.'
        );
    }

    /**
     * Test: bots in human-founded alliances are untouched by the rule.
     */
    public function testHumanAllianceExempt(): void
    {
        $founder = User::factory()->create();
        $alliance = resolve(AllianceService::class)->createAlliance(
            $founder->id,
            'HML' . substr(md5((string) mt_rand()), 0, 5),
            'Human League ' . substr(md5((string) rand()), 0, 6)
        );

        $subject = $this->createBot();
        AllianceMember::create([
            'alliance_id' => $alliance->id,
            'user_id' => $subject->user_id,
            'rank_id' => null,
            'joined_at' => now(),
        ]);
        $subjectUser = User::find($subject->user_id);
        if ($subjectUser !== null) {
            $subjectUser->alliance_id = $alliance->id;
            $subjectUser->save();
        }

        mt_srand(self::FIRE_SEED);
        resolve(BotAllianceService::class)->runHeartbeatDuties($subject);

        $this->assertNotNull(
            AllianceMember::query()->where('alliance_id', $alliance->id)->where('user_id', $subject->user_id)->first(),
            'Human alliances have no bot leaving rule.'
        );

        $subject->refresh();
        $this->assertNull($subject->last_alliance_leave_roll_at);
    }
}
