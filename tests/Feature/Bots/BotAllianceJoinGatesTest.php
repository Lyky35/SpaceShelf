<?php

namespace Tests\Feature\Bots;

use Illuminate\Support\Facades\Artisan;
use OGame\Bots\BotAllianceService;
use OGame\Models\Alliance;
use OGame\Models\AllianceApplication;
use OGame\Models\AllianceInvitation;
use OGame\Models\AllianceMember;
use OGame\Models\Bot;
use OGame\Models\DiplomacyState;
use OGame\Models\Highscore;
use OGame\Models\Message;
use OGame\Models\User;
use OGame\Services\AllianceService;
use OGame\Services\DiplomacyService;
use Tests\IsolatedAccountTestCase;

/**
 * D-8 join gates + application auto-review for bot-founded alliances
 * (docs/DIPLOMACY-PLAN.md, fork-original best-effort — NOT documented
 * upstream): players only apply when not at war with members, not
 * outscoring the leader, and spots are free; bot alliances invite
 * shared-enemy targets and review applications on bot heartbeats.
 */
class BotAllianceJoinGatesTest extends IsolatedAccountTestCase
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
     * Declare an active war between two accounts.
     */
    private function declareWar(int $declarerId, int $targetId): void
    {
        resolve(DiplomacyService::class)->declareWar($declarerId, $targetId);
    }

    /**
     * Create a fresh alliance founded by a bot (marks it a bot alliance).
     */
    private function makeBotAlliance(Bot $founderBot): Alliance
    {
        return resolve(AllianceService::class)->createAlliance(
            (int) $founderBot->user_id,
            'BOT' . substr(md5((string) mt_rand()), 0, 5),
            'Bot Realm ' . substr(md5((string) rand()), 0, 6)
        );
    }

    /**
     * Test: at war with a member blocks applying to a bot alliance.
     */
    public function testWarWithMemberBlocksApplication(): void
    {
        $founder = $this->createBot();
        $alliance = $this->makeBotAlliance($founder);
        $applicant = User::factory()->create();

        $this->declareWar((int) $founder->user_id, $applicant->id);

        $this->expectExceptionMessage(__('t_ingame.alliance.err_gate_war'));
        resolve(AllianceService::class)->applyToAlliance($applicant->id, $alliance->id);
    }

    /**
     * Test: outscoring the alliance leader blocks applying.
     */
    public function testHighScoreBlocksApplication(): void
    {
        $founder = $this->createBot();
        $alliance = $this->makeBotAlliance($founder);
        $applicant = User::factory()->create();

        $this->setScore((int) $founder->user_id, 1000);
        $this->setScore($applicant->id, 1001);

        $this->expectExceptionMessage(__('t_ingame.alliance.err_gate_score'));
        resolve(AllianceService::class)->applyToAlliance($applicant->id, $alliance->id);
    }

    /**
     * Test: a full bot alliance (max_members reached) blocks applications.
     */
    public function testFullAllianceBlocksApplication(): void
    {
        $founder = $this->createBot();
        $alliance = $this->makeBotAlliance($founder);

        // Fill every slot beside the founder's, so the alliance sits exactly
        // at whatever the configured ceiling is — no hardcoded member count.
        $slots = max(0, (int) config('bots.alliance.max_members', 24) - 1);
        for ($i = 0; $i < $slots; $i++) {
            AllianceMember::create([
                'alliance_id' => $alliance->id,
                'user_id' => User::factory()->create()->id,
                'rank_id' => null,
                'joined_at' => now(),
            ]);
        }

        $this->expectExceptionMessage(__('t_ingame.alliance.err_gate_full'));
        resolve(AllianceService::class)->applyToAlliance(User::factory()->create()->id, $alliance->id);
    }

    /**
     * Test: the same gates are NOT applied to human-founded alliances.
     */
    public function testGatesNotAppliedToHumanAlliance(): void
    {
        $founder = User::factory()->create();
        $alliance = resolve(AllianceService::class)->createAlliance(
            $founder->id,
            'HUM' . substr(md5((string) mt_rand()), 0, 5),
            'Human League ' . substr(md5((string) rand()), 0, 6)
        );

        $applicant = User::factory()->create();
        $this->declareWar($founder->id, $applicant->id);
        $this->setScore($applicant->id, 999999);

        $application = resolve(AllianceService::class)->applyToAlliance($applicant->id, $alliance->id);

        $this->assertTrue($application->isPending());
    }

    /**
     * Test: a qualifying application is auto-accepted end-to-end on the
     * bot's heartbeat duties (membership + game message).
     */
    public function testAutoReviewAcceptsQualifyingApplication(): void
    {
        $founder = $this->createBot();
        $alliance = $this->makeBotAlliance($founder);

        $this->setScore((int) $founder->user_id, 5000);
        $applicant = User::factory()->create();
        $this->setScore($applicant->id, 100);

        $application = resolve(AllianceService::class)->applyToAlliance($applicant->id, $alliance->id);

        resolve(BotAllianceService::class)->runHeartbeatDuties($founder);

        $application->refresh();
        $this->assertEquals(AllianceApplication::STATUS_ACCEPTED, $application->status);

        $applicant->refresh();
        $this->assertEquals($alliance->id, $applicant->alliance_id);

        $this->assertTrue(
            Message::query()->where('user_id', $applicant->id)->where('key', 'alliance_application_accepted')->exists(),
            'The applicant must receive the acceptance message.'
        );
    }

    /**
     * Test: an application whose applicant went to war with a member since
     * applying is auto-rejected on the next review.
     */
    public function testAutoReviewRejectsWarApplication(): void
    {
        $founder = $this->createBot();
        $alliance = $this->makeBotAlliance($founder);

        $applicant = User::factory()->create();
        $application = resolve(AllianceService::class)->applyToAlliance($applicant->id, $alliance->id);

        $this->declareWar((int) $founder->user_id, $applicant->id);

        resolve(BotAllianceService::class)->runHeartbeatDuties($founder);

        $application->refresh();
        $this->assertEquals(AllianceApplication::STATUS_REJECTED, $application->status);

        $applicant->refresh();
        $this->assertNull($applicant->alliance_id);

        $this->assertTrue(
            Message::query()->where('user_id', $applicant->id)->where('key', 'alliance_application_rejected')->exists(),
            'The applicant must receive the rejection message.'
        );
    }

    /**
     * Test: the diplomacy pass invites alliance-less accounts that share a
     * war enemy with a bot alliance (two hops: member -> enemy -> partner).
     */
    public function testPassInvitesSharedEnemyTargets(): void
    {
        $botA = $this->createBot();
        $botB = $this->createBot();
        $enemy = User::factory()->create();
        $ally = User::factory()->create();

        $this->setScore((int) $botA->user_id, 4000);
        $this->setScore((int) $botB->user_id, 3000);

        $this->declareWar((int) $botA->user_id, $enemy->id);
        $this->declareWar((int) $botB->user_id, $enemy->id);
        $this->declareWar($ally->id, $enemy->id);

        config(['bots.alliance.min_found_score' => 1000]);

        $result = resolve(BotAllianceService::class)->runFoundingPass();

        $this->assertSame(1, $result['alliances']);
        $this->assertSame(1, $result['invited']);

        $alliance = Alliance::query()->where('founder_user_id', $botA->user_id)->firstOrFail();

        $this->assertTrue(
            AllianceInvitation::query()
                ->where('alliance_id', $alliance->id)
                ->where('user_id', $ally->id)
                ->where('status', AllianceInvitation::STATUS_PENDING)
                ->exists(),
            'The shared-enemy player must be invited.'
        );

        // The enemy itself is never invited.
        $this->assertFalse(
            AllianceInvitation::query()->where('alliance_id', $alliance->id)->where('user_id', $enemy->id)->exists()
        );
    }

    /**
     * Test: pending invitations are capped at max_invites per alliance.
     */
    public function testInviteCapEnforced(): void
    {
        $botA = $this->createBot();
        $botB = $this->createBot();
        $enemy = User::factory()->create();

        $this->setScore((int) $botA->user_id, 4000);
        $this->setScore((int) $botB->user_id, 3000);

        $this->declareWar((int) $botA->user_id, $enemy->id);
        $this->declareWar((int) $botB->user_id, $enemy->id);

        for ($i = 0; $i < 14; $i++) {
            $this->declareWar(User::factory()->create()->id, $enemy->id);
        }

        config(['bots.alliance.min_found_score' => 1000]);

        $result = resolve(BotAllianceService::class)->runFoundingPass();

        $this->assertSame(1, $result['alliances']);
        $this->assertSame(12, $result['invited']);
    }

    /**
     * Test: no invites go out while the alliance already sits at the
     * membership ceiling.
     */
    public function testMemberCapBlocksInvites(): void
    {
        $botA = $this->createBot();
        $botB = $this->createBot();
        $enemy = User::factory()->create();

        $this->setScore((int) $botA->user_id, 4000);
        $this->setScore((int) $botB->user_id, 3000);

        $this->declareWar((int) $botA->user_id, $enemy->id);
        $this->declareWar((int) $botB->user_id, $enemy->id);
        $this->declareWar(User::factory()->create()->id, $enemy->id);

        config(['bots.alliance.min_found_score' => 1000]);
        config(['bots.alliance.max_members' => 2]);

        $result = resolve(BotAllianceService::class)->runFoundingPass();

        $this->assertSame(1, $result['alliances']);
        $this->assertSame(0, $result['invited']);
    }

    /**
     * Test: a bot invited by a bot alliance auto-accepts on its next
     * heartbeat duties while the shared enemy still applies.
     */
    public function testBotInviteeAutoAcceptsAtHeartbeat(): void
    {
        $botA = $this->createBot();
        $botB = $this->createBot();
        $botC = $this->createBot();
        $enemy = User::factory()->create();

        $this->setScore((int) $botA->user_id, 4000);
        $this->setScore((int) $botB->user_id, 3000);

        $this->declareWar((int) $botA->user_id, $enemy->id);
        $this->declareWar((int) $botB->user_id, $enemy->id);

        config(['bots.alliance.min_found_score' => 1000]);

        $service = resolve(BotAllianceService::class);
        $service->runFoundingPass();

        // Bot C enters the war afterwards, so the next pass invites it.
        $this->declareWar((int) $botC->user_id, $enemy->id);
        $second = $service->runFoundingPass();
        $this->assertSame(1, $second['invited']);

        $service->runHeartbeatDuties($botC);

        $botCUser = User::find($botC->user_id);
        $this->assertNotNull($botCUser);
        $this->assertNotNull($botCUser->alliance_id, 'The invited bot must join the bot alliance.');

        $this->assertSame(0, AllianceInvitation::query()->where('user_id', $botC->user_id)->where('status', AllianceInvitation::STATUS_PENDING)->count());
    }

    /**
     * Test: the invitee auto-accept is skipped once the shared wars expired.
     */
    public function testBotInviteeSkippedWhenWarsExpired(): void
    {
        $botA = $this->createBot();
        $botB = $this->createBot();
        $botC = $this->createBot();
        $enemy = User::factory()->create();

        $this->setScore((int) $botA->user_id, 4000);
        $this->setScore((int) $botB->user_id, 3000);

        $this->declareWar((int) $botA->user_id, $enemy->id);
        $this->declareWar((int) $botB->user_id, $enemy->id);

        config(['bots.alliance.min_found_score' => 1000]);

        $service = resolve(BotAllianceService::class);
        $service->runFoundingPass();

        // Bot C enters the war afterwards and gets invited by the next pass.
        $this->declareWar((int) $botC->user_id, $enemy->id);
        $second = $service->runFoundingPass();
        $this->assertSame(1, $second['invited']);

        // Then the wars expire before C's heartbeat gets around to it.
        DiplomacyState::query()->update(['war_expires_at' => now()->subDay()]);

        $service->runHeartbeatDuties($botC);

        $botCUser = User::find($botC->user_id);
        $this->assertNotNull($botCUser);
        $this->assertTrue(
            AllianceInvitation::query()->where('user_id', $botC->user_id)->where('status', AllianceInvitation::STATUS_PENDING)->exists(),
            'The invitation must stay pending once the casus belli expired.'
        );
    }

    /**
     * Test: accepting an invitation into a full bot alliance is refused.
     */
    public function testInvitationAcceptEnforcesMemberCap(): void
    {
        $founder = $this->createBot();
        $alliance = $this->makeBotAlliance($founder);

        // Fill every slot beside the founder's, so the alliance sits exactly
        // at whatever the configured ceiling is — no hardcoded member count.
        $slots = max(0, (int) config('bots.alliance.max_members', 24) - 1);
        for ($i = 0; $i < $slots; $i++) {
            AllianceMember::create([
                'alliance_id' => $alliance->id,
                'user_id' => User::factory()->create()->id,
                'rank_id' => null,
                'joined_at' => now(),
            ]);
        }

        $target = User::factory()->create();
        $invitation = resolve(AllianceService::class)->inviteToAlliance(
            (int) $founder->user_id,
            $alliance->id,
            $target->id
        );

        $this->expectExceptionMessage(__('t_ingame.alliance.err_gate_full'));
        resolve(AllianceService::class)->respondToInvitation((int) $invitation->id, $target->id, true);
    }
}
