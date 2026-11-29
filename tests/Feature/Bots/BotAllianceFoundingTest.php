<?php

namespace Tests\Feature\Bots;

use Illuminate\Support\Facades\Artisan;
use OGame\Bots\AllianceNameGenerator;
use OGame\Bots\BotAllianceService;
use OGame\Bots\BotRetirementService;
use OGame\Models\Alliance;
use OGame\Models\AllianceMember;
use OGame\Models\AllianceRank;
use OGame\Models\Bot;
use OGame\Models\DiplomacyState;
use OGame\Models\Highscore;
use OGame\Models\User;
use OGame\Services\AllianceService;
use OGame\Services\DiplomacyService;
use Tests\IsolatedAccountTestCase;

/**
 * Bot alliance founding pass (docs/DIPLOMACY-PLAN.md step D-7, fork-original
 * best-effort — NOT documented upstream): unallied bots sharing a war enemy
 * found a themed alliance with a three-rank ladder; retiring founder bots
 * hand the alliance on instead of deleting it.
 */
class BotAllianceFoundingTest extends IsolatedAccountTestCase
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
     * Seed general + military highscore numbers for a user.
     */
    private function setScores(int $userId, int $general, int $military): void
    {
        $row = Highscore::query()->where('player_id', $userId)->first();

        if ($row === null) {
            Highscore::forceCreate(['player_id' => $userId, 'general' => $general, 'military' => $military]);

            return;
        }

        $row->general = $general;
        $row->military = $military;
        $row->save();
    }

    /**
     * Declare an active war between two accounts.
     */
    private function declareWar(int $declarerId, int $targetId): void
    {
        resolve(DiplomacyService::class)->declareWar($declarerId, $targetId);
    }

    /**
     * Test that two bots at war with the same enemy found one alliance,
     * led by the higher-scoring bot, with the three-rank family ladder.
     */
    public function testSharedWarEnemyFoundsAlliance(): void
    {
        $botA = $this->createBot();
        $botB = $this->createBot();
        $enemy = User::factory()->create();

        $this->setScores((int) $botA->user_id, 3000, 1000);
        $this->setScores((int) $botB->user_id, 2500, 500);

        $this->declareWar((int) $botA->user_id, $enemy->id);
        $this->declareWar((int) $botB->user_id, $enemy->id);

        config(['bots.alliance.min_found_score' => 1000]);

        $result = resolve(BotAllianceService::class)->runFoundingPass();

        $this->assertSame(1, $result['alliances']);
        $this->assertSame(1, $result['members']);

        $alliance = Alliance::query()->where('founder_user_id', $botA->user_id)->first();
        $this->assertNotNull($alliance, 'The higher-scoring bot must found the alliance.');

        // Theme identity comes from the config word lists.
        $nameParts = explode(' ', $alliance->alliance_name);
        $this->assertCount(2, $nameParts);
        $this->assertContains($nameParts[0], config('bots.alliance.name_prefixes'));
        $this->assertContains($nameParts[1], config('bots.alliance.name_suffixes'));
        $this->assertGreaterThanOrEqual(3, strlen($alliance->alliance_tag));
        $this->assertLessThanOrEqual(8, strlen($alliance->alliance_tag));

        // Both bots are members; the second one joined via AllianceMember.
        $memberIds = AllianceMember::query()->where('alliance_id', $alliance->id)->pluck('user_id')->all();
        sort($memberIds);
        $this->assertSame(
            [(int) $botA->user_id, (int) $botB->user_id],
            $memberIds,
            'Both war partners must be alliance members.'
        );

        $botBUser = User::find($botB->user_id);
        $this->assertNotNull($botBUser);
        $this->assertEquals($alliance->id, $botBUser->alliance_id);

        // Three same-family ranks; top rank carries the founding-permission set.
        $rankQuery = AllianceRank::query()->where('alliance_id', $alliance->id)->orderBy('sort_order');
        $topRank = $rankQuery->take(1)->firstOrFail();
        $midRank = (clone $rankQuery)->skip(1)->take(1)->firstOrFail();
        $lowRank = (clone $rankQuery)->skip(2)->take(1)->firstOrFail();

        $this->assertCount(3, $alliance->ranks);

        $suffix = $nameParts[1];
        $this->assertSame($suffix . ' Command', $topRank->rank_name);
        $this->assertSame($suffix . ' Officers', $midRank->rank_name);
        $this->assertSame($suffix . ' Recruits', $lowRank->rank_name);

        $this->assertTrue($topRank->hasPermission(AllianceRank::PERMISSION_MANAGE_ALLY));
        $this->assertTrue($topRank->hasPermission(AllianceRank::PERMISSION_EDIT_APPLICATIONS));
        $this->assertTrue($topRank->hasPermission(AllianceRank::PERMISSION_INVITE_USERS));
        $this->assertTrue($topRank->hasPermission(AllianceRank::PERMISSION_RIGHT_HAND));
        $this->assertFalse($lowRank->hasPermission(AllianceRank::PERMISSION_INVITE_USERS));

        // The single non-founder member lands in the top rank (ceil(1/3) cut).
        $memberB = AllianceMember::query()
            ->where('alliance_id', $alliance->id)
            ->where('user_id', $botB->user_id)
            ->first();
        $this->assertNotNull($memberB);
        $this->assertEquals($topRank->id, $memberB->rank_id);
    }

    /**
     * Test that the name generator is deterministic under a seeded draw and
     * reuses the alliance suffix for its rank family.
     */
    public function testNameGeneratorIsDeterministicUnderSeed(): void
    {
        $generator = resolve(AllianceNameGenerator::class);

        mt_srand(4242);
        $first = $generator->generate();
        mt_srand(4242);
        $second = $generator->generate();

        $this->assertSame($first['name'], $second['name']);
        $this->assertSame($first['tag'], $second['tag']);

        $this->assertSame(
            ['Nebula Command', 'Nebula Officers', 'Nebula Recruits'],
            $generator->rankNames('Nebula')
        );
    }

    /**
     * Test that a group below the combined score threshold does not found.
     */
    public function testBelowMinScoreDoesNotFound(): void
    {
        $botA = $this->createBot();
        $botB = $this->createBot();
        $enemy = User::factory()->create();

        $this->setScores((int) $botA->user_id, 100, 0);
        $this->setScores((int) $botB->user_id, 100, 0);

        $this->declareWar((int) $botA->user_id, $enemy->id);
        $this->declareWar((int) $botB->user_id, $enemy->id);

        config(['bots.alliance.min_found_score' => 50000]);

        $result = resolve(BotAllianceService::class)->runFoundingPass();

        $this->assertSame(0, $result['alliances']);
        $this->assertNull(Alliance::query()->where('founder_user_id', $botA->user_id)->first());

        $botAUser = User::find($botA->user_id);
        $this->assertNotNull($botAUser);
        $this->assertNull($botAUser->alliance_id);
    }

    /**
     * Test that a lone bot at war does not found anything (group too small).
     */
    public function testSoloWarBotDoesNotFound(): void
    {
        $bot = $this->createBot();
        $enemy = User::factory()->create();

        $this->setScores((int) $bot->user_id, 99999, 99999);
        $this->declareWar((int) $bot->user_id, $enemy->id);

        config(['bots.alliance.min_found_score' => 0]);

        $result = resolve(BotAllianceService::class)->runFoundingPass();

        $this->assertSame(0, $result['alliances']);
    }

    /**
     * Test that a second pass over already-allied bots founds nothing new.
     */
    public function testNoDoubleFoundWhileMembersStayAllied(): void
    {
        $botA = $this->createBot();
        $botB = $this->createBot();
        $enemy = User::factory()->create();

        $this->setScores((int) $botA->user_id, 4000, 0);
        $this->setScores((int) $botB->user_id, 3000, 0);

        $this->declareWar((int) $botA->user_id, $enemy->id);
        $this->declareWar((int) $botB->user_id, $enemy->id);

        config(['bots.alliance.min_found_score' => 1000]);

        $service = resolve(BotAllianceService::class);
        $service->runFoundingPass();
        $second = $service->runFoundingPass();

        $this->assertSame(0, $second['alliances']);
        $this->assertSame(1, Alliance::query()->where('founder_user_id', $botA->user_id)->count());
    }

    /**
     * Test that expired wars do not seed founding groups.
     */
    public function testExpiredWarsAreIgnored(): void
    {
        $botA = $this->createBot();
        $botB = $this->createBot();
        $enemy = User::factory()->create();

        $this->setScores((int) $botA->user_id, 4000, 0);
        $this->setScores((int) $botB->user_id, 3000, 0);

        $this->declareWar((int) $botA->user_id, $enemy->id);
        $this->declareWar((int) $botB->user_id, $enemy->id);

        DiplomacyState::query()->update(['war_expires_at' => now()->subDay()]);

        config(['bots.alliance.min_found_score' => 1000]);

        $result = resolve(BotAllianceService::class)->runFoundingPass();

        $this->assertSame(0, $result['alliances']);
    }

    /**
     * Test that a retiring founder bot hands the alliance to its top
     * remaining member instead of cascading it into oblivion.
     */
    public function testFounderRetirementHandsOffAlliance(): void
    {
        $botA = $this->createBot();
        $botB = $this->createBot();
        $enemy = User::factory()->create();

        $this->setScores((int) $botA->user_id, 4000, 0);
        $this->setScores((int) $botB->user_id, 3000, 0);

        $this->declareWar((int) $botA->user_id, $enemy->id);
        $this->declareWar((int) $botB->user_id, $enemy->id);

        config(['bots.alliance.min_found_score' => 1000]);

        resolve(BotAllianceService::class)->runFoundingPass();

        $alliance = Alliance::query()->where('founder_user_id', $botA->user_id)->firstOrFail();

        $this->assertTrue(resolve(BotRetirementService::class)->retire($botA));

        $alliance->refresh();
        $this->assertNotNull($alliance, 'The alliance must survive its founding bot.');
        $this->assertEquals($botB->user_id, $alliance->founder_user_id);

        $memberB = AllianceMember::query()
            ->where('alliance_id', $alliance->id)
            ->where('user_id', $botB->user_id)
            ->first();
        $this->assertNotNull($memberB);
        $this->assertNull($memberB->rank_id, 'The new founder must be rank-less.');

        $botBUser = User::find($botB->user_id);
        $this->assertNotNull($botBUser);
        $this->assertEquals($alliance->id, $botBUser->alliance_id);
    }

    /**
     * Test that a retiring solo founder disbands its empty alliance.
     */
    public function testSoloFounderRetirementDisbandsAlliance(): void
    {
        $bot = $this->createBot();

        $alliance = resolve(AllianceService::class)->createAlliance(
            (int) $bot->user_id,
            'SOL' . substr(md5((string) mt_rand()), 0, 5),
            'Solo Alliance ' . substr(md5((string) rand()), 0, 6)
        );

        $this->assertTrue(resolve(BotRetirementService::class)->retire($bot));

        $this->assertNull(Alliance::query()->find($alliance->id));
    }
}
