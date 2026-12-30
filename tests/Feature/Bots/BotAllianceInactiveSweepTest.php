<?php

namespace Tests\Feature\Bots;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use OGame\Bots\BotAllianceService;
use OGame\Models\Alliance;
use OGame\Models\AllianceMember;
use OGame\Models\Bot;
use OGame\Models\User;
use OGame\Services\AllianceService;
use Tests\IsolatedAccountTestCase;

/**
 * Inactive-member sweep for bot alliances (docs/DIPLOMACY-PLAN.md §8,
 * fork-original best-effort — NOT documented upstream): every bot diplomacy
 * cycle removes quiet members — bots on a population hiatus and humans past
 * the inactivity window — through their founder. The founder anchors and is
 * never removed; humans in vacation mode are never swept; human-founded
 * alliances are not swept.
 *
 * The sweep runs over every bot-founded alliance in the database, so the
 * tests assert against the tested alliance's own membership (count deltas
 * and per-member rows) — the global removed count also includes alliances
 * from the live database the suite shares.
 */
class BotAllianceInactiveSweepTest extends IsolatedAccountTestCase
{
    /**
     * Create one full bot account and return its meta row.
     */
    private function createBot(): Bot
    {
        $this->assertSame(0, Artisan::call('spaceshelf:bot:create', ['--count' => 1, '--profile' => 'general']));

        return Bot::query()->orderByDesc('id')->firstOrFail();
    }

    /**
     * Build a bot alliance: the founder bot (member row comes from
     * createAlliance) plus the given member user ids.
     *
     * @param array<int, int> $memberIds
     */
    private function makeBotAlliance(Bot $founderBot, array $memberIds): Alliance
    {
        $alliance = resolve(AllianceService::class)->createAlliance(
            (int) $founderBot->user_id,
            'SWP' . substr(md5((string) mt_rand()), 0, 5),
            'Sweep Realm ' . substr(md5((string) rand()), 0, 6)
        );

        foreach ($memberIds as $memberId) {
            AllianceMember::create([
                'alliance_id' => $alliance->id,
                'user_id' => $memberId,
                'rank_id' => null,
                'joined_at' => now(),
            ]);

            $member = User::find($memberId);
            if ($member !== null) {
                $member->alliance_id = $alliance->id;
                $member->save();
            }
        }

        return $alliance;
    }

    /**
     * Put a bot on a population hiatus (the inactive_since flag).
     */
    private function setHiatus(Bot $bot): void
    {
        Bot::query()->whereKey($bot->id)->update(['inactive_since' => now()]);
    }

    /**
     * Set a human member's last-activity clock to N days ago.
     */
    private function setLastActivity(int $userId, int $daysAgo): void
    {
        User::query()->whereKey($userId)->update(['time' => (string) now()->subDays($daysAgo)->timestamp]);
    }

    /**
     * Number of member rows in an alliance (the per-alliance invariant the
     * sweep must preserve or reduce — unaffected by other alliances).
     */
    private function memberCount(Alliance $alliance): int
    {
        return AllianceMember::query()->where('alliance_id', $alliance->id)->count();
    }

    /**
     * Run the sweep with a refreshed bot-id cache so every bot created in
     * this test is visible (botUserIds() is cached for 300 s in production).
     *
     * @return array{removed: int}
     */
    private function runSweep(): array
    {
        Cache::forget('bots:user_ids');

        return resolve(BotAllianceService::class)->runInactiveMemberSweep();
    }

    /**
     * Test: a bot member on a population hiatus is removed, while an active
     * bot member stays.
     */
    public function testInactiveBotOnHiatusIsRemoved(): void
    {
        $founder = $this->createBot();
        $inactiveBot = $this->createBot();
        $activeBot = $this->createBot();

        $alliance = $this->makeBotAlliance($founder, [(int) $inactiveBot->user_id, (int) $activeBot->user_id]);
        $this->setHiatus($inactiveBot);

        $before = $this->memberCount($alliance);
        $result = $this->runSweep();

        $this->assertSame($before - 1, $this->memberCount($alliance), 'The sweep must remove exactly the inactive member.');
        $this->assertGreaterThanOrEqual(1, $result['removed'], 'The removed count must include the kicked member.');
        $this->assertNull(
            AllianceMember::query()->where('alliance_id', $alliance->id)->where('user_id', $inactiveBot->user_id)->first(),
            'The hiatused bot must be removed from the alliance.'
        );
        $this->assertNull(User::find($inactiveBot->user_id)?->alliance_id, 'The kicked bot must be alliance-less.');
        $this->assertNotNull(
            AllianceMember::query()->where('alliance_id', $alliance->id)->where('user_id', $activeBot->user_id)->first(),
            'An active bot must stay in the alliance.'
        );
    }

    /**
     * Test: a human member past the inactivity window is removed.
     */
    public function testInactiveHumanIsRemoved(): void
    {
        $founder = $this->createBot();
        $human = User::factory()->create();
        $this->setLastActivity($human->id, 10); // past the 7-day window

        $alliance = $this->makeBotAlliance($founder, [$human->id]);

        $before = $this->memberCount($alliance);
        $result = $this->runSweep();

        $this->assertSame($before - 1, $this->memberCount($alliance), 'The sweep must remove exactly the inactive member.');
        $this->assertGreaterThanOrEqual(1, $result['removed'], 'The removed count must include the kicked member.');
        $this->assertNull(
            AllianceMember::query()->where('alliance_id', $alliance->id)->where('user_id', $human->id)->first(),
            'The inactive human must be removed from the alliance.'
        );
        $this->assertNull(User::find($human->id)?->alliance_id, 'The kicked human must be alliance-less.');
    }

    /**
     * Test: a human member inside the inactivity window stays.
     */
    public function testRecentHumanStays(): void
    {
        $founder = $this->createBot();
        $human = User::factory()->create();
        $this->setLastActivity($human->id, 3); // inside the window

        $alliance = $this->makeBotAlliance($founder, [$human->id]);

        $before = $this->memberCount($alliance);
        $this->runSweep();

        $this->assertSame($before, $this->memberCount($alliance), 'The sweep must not touch an active alliance.');
        $this->assertNotNull(
            AllianceMember::query()->where('alliance_id', $alliance->id)->where('user_id', $human->id)->first(),
            'A recent human must stay in the alliance.'
        );
    }

    /**
     * Test: a human in vacation mode is never swept, however stale its
     * activity clock is — vacation pauses the account, it is not silence.
     */
    public function testVacationModeHumanStays(): void
    {
        $founder = $this->createBot();
        $human = User::factory()->create();
        $this->setLastActivity($human->id, 30); // far past the window …
        User::query()->whereKey($human->id)->update(['vacation_mode' => true]); // … but on vacation

        $alliance = $this->makeBotAlliance($founder, [$human->id]);

        $before = $this->memberCount($alliance);
        $this->runSweep();

        $this->assertSame($before, $this->memberCount($alliance), 'The sweep must not touch a vacationing member.');
        $this->assertNotNull(
            AllianceMember::query()->where('alliance_id', $alliance->id)->where('user_id', $human->id)->first(),
            'A vacationing human must stay in the alliance.'
        );
    }

    /**
     * Test: the founder anchors — an inactive founder is never removed, and
     * the other members are still swept around it.
     */
    public function testFounderIsNeverRemoved(): void
    {
        $founder = $this->createBot();
        $activeBot = $this->createBot();

        $alliance = $this->makeBotAlliance($founder, [(int) $activeBot->user_id]);
        $this->setHiatus($founder); // the founder itself goes quiet

        $before = $this->memberCount($alliance);
        $this->runSweep();

        $this->assertSame($before, $this->memberCount($alliance), 'The founder anchors; membership must not shrink.');
        $this->assertNotNull(User::find($founder->user_id)?->alliance_id, 'The founder anchors the alliance.');
        $this->assertNotNull(
            AllianceMember::query()->where('alliance_id', $alliance->id)->where('user_id', $founder->user_id)->first()
        );
        $this->assertNotNull(
            AllianceMember::query()->where('alliance_id', $alliance->id)->where('user_id', $activeBot->user_id)->first(),
            'The active member stays while the founder anchors.'
        );
    }

    /**
     * Test: human-founded alliances are not swept — an inactive bot member
     * of a human alliance stays.
     */
    public function testHumanAllianceUntouched(): void
    {
        $founder = User::factory()->create(); // human founder
        $alliance = resolve(AllianceService::class)->createAlliance(
            $founder->id,
            'HUM' . substr(md5((string) mt_rand()), 0, 5),
            'Human Realm ' . substr(md5((string) rand()), 0, 6)
        );

        $inactiveBot = $this->createBot();
        AllianceMember::create([
            'alliance_id' => $alliance->id,
            'user_id' => $inactiveBot->user_id,
            'rank_id' => null,
            'joined_at' => now(),
        ]);
        $inactiveBotUser = User::find($inactiveBot->user_id);
        if ($inactiveBotUser !== null) {
            $inactiveBotUser->alliance_id = $alliance->id;
            $inactiveBotUser->save();
        }
        $this->setHiatus($inactiveBot);

        $before = $this->memberCount($alliance);
        $this->runSweep();

        $this->assertSame($before, $this->memberCount($alliance), 'Human alliances have no inactive-member sweep.');
        $this->assertNotNull(
            AllianceMember::query()->where('alliance_id', $alliance->id)->where('user_id', $inactiveBot->user_id)->first(),
            'Human alliances have no inactive-member sweep.'
        );
    }

    /**
     * Test: the sweep switch off leaves every inactive member in place.
     */
    public function testSweepCanBeDisabled(): void
    {
        config(['bots.alliance.inactive_sweep.enabled' => false]);

        $founder = $this->createBot();
        $inactiveBot = $this->createBot();

        $alliance = $this->makeBotAlliance($founder, [(int) $inactiveBot->user_id]);
        $this->setHiatus($inactiveBot);

        $before = $this->memberCount($alliance);
        $this->runSweep();

        $this->assertSame($before, $this->memberCount($alliance), 'A disabled sweep must not remove anyone.');
        $this->assertNotNull(
            AllianceMember::query()->where('alliance_id', $alliance->id)->where('user_id', $inactiveBot->user_id)->first(),
            'A disabled sweep must not remove anyone.'
        );
    }
}
