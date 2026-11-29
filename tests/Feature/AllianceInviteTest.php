<?php

namespace Tests\Feature;

use Exception;
use OGame\Models\Alliance;
use OGame\Models\AllianceInvitation;
use OGame\Models\AllianceMember;
use OGame\Models\AllianceRank;
use OGame\Models\Message;
use OGame\Models\User;
use OGame\Services\AllianceService;
use Tests\IsolatedAccountTestCase;

/**
 * Tests for the fork-original alliance invitation flow (officer invites +
 * accept/decline). Best-effort implementation mirroring reported vanilla
 * behavior, NOT documented upstream.
 */
class AllianceInviteTest extends IsolatedAccountTestCase
{
    /**
     * @var int|null Alliance created during the current test (cleanup in tearDown).
     */
    private ?int $createdAllianceId = null;

    /**
     * @var array<int> Extra user ids created during tests (cleanup in tearDown).
     */
    private static array $extraUserIds = [];

    /**
     * Clean up alliance + invitation + user state created by these tests.
     */
    protected function tearDown(): void
    {
        if ($this->createdAllianceId !== null) {
            // Members + invitations cascade from the alliance row.
            Alliance::where('id', $this->createdAllianceId)->delete();
            $this->createdAllianceId = null;
        }

        while (!empty(self::$extraUserIds)) {
            $userId = array_shift(self::$extraUserIds);
            User::where('id', $userId)->update(['alliance_id' => null]);
        }

        User::where('id', $this->currentUserId)->update(['alliance_id' => null]);

        parent::tearDown();
    }

    /**
     * Create a founder alliance for the current test user.
     */
    private function makeAlliance(): Alliance
    {
        $allianceService = resolve(AllianceService::class);
        $alliance = $allianceService->createAlliance(
            $this->currentUserId,
            'INV' . substr(md5((string) mt_rand()), 0, 5),
            'Invite Alliance ' . substr(md5((string) rand()), 0, 8)
        );
        $this->createdAllianceId = $alliance->id;

        return $alliance;
    }

    /**
     * Create a fresh alliance-less user with a home planet
     * (the global middleware rejects requests from planet-less users).
     */
    private function makeOutsideUser(): User
    {
        $user = User::factory()->create();
        self::$extraUserIds[] = $user->id;

        $this->createPlanetAtSafeCoordinate($user->id);

        return $user;
    }

    /**
     * Test that inviting a player creates a pending invitation and a message.
     */
    public function testInviteCreatesPendingInvitationAndMessage(): void
    {
        $alliance = $this->makeAlliance();
        $target = $this->makeOutsideUser();

        $invitation = resolve(AllianceService::class)->inviteToAlliance($this->currentUserId, $alliance->id, $target->id);

        $this->assertTrue($invitation->isPending());
        $this->assertEquals($target->id, $invitation->user_id);
        $this->assertEquals($this->currentUserId, $invitation->invited_by_user_id);

        $this->assertTrue(
            Message::where('user_id', $target->id)->where('key', 'alliance_invite_received')->exists(),
            'Invited player did not receive the invitation message.'
        );
    }

    /**
     * Test that accepting an invitation joins with the newcomer (lowest) rank.
     */
    public function testAcceptInvitationJoinsWithNewcomerRank(): void
    {
        $alliance = $this->makeAlliance();
        $target = $this->makeOutsideUser();

        // A custom rank becomes the newcomer rank (lowest = highest sort_order).
        $allianceService = resolve(AllianceService::class);
        $rank = $allianceService->createRank($alliance->id, 'Recruit', [AllianceRank::PERMISSION_SEE_MEMBERS], $this->currentUserId);

        $invitation = $allianceService->inviteToAlliance($this->currentUserId, $alliance->id, $target->id);
        $allianceService->respondToInvitation($invitation->id, $target->id, true);

        $member = AllianceMember::where('alliance_id', $alliance->id)->where('user_id', $target->id)->first();
        $this->assertNotNull($member, 'Invited user did not become a member.');
        $this->assertEquals($rank->id, $member->rank_id, 'User did not join with the newcomer rank.');

        $target->refresh();
        $this->assertEquals($alliance->id, $target->alliance_id);

        $invitation->refresh();
        $this->assertEquals(AllianceInvitation::STATUS_ACCEPTED, $invitation->status);

        $this->assertTrue(
            Message::where('user_id', $this->currentUserId)->where('key', 'alliance_invite_responded')->exists(),
            'Inviter did not receive the response message.'
        );
    }

    /**
     * Test declining an invitation keeps the player alliance-less.
     */
    public function testDeclineInvitation(): void
    {
        $alliance = $this->makeAlliance();
        $target = $this->makeOutsideUser();

        $allianceService = resolve(AllianceService::class);
        $invitation = $allianceService->inviteToAlliance($this->currentUserId, $alliance->id, $target->id);
        $allianceService->respondToInvitation($invitation->id, $target->id, false);

        $invitation->refresh();
        $this->assertEquals(AllianceInvitation::STATUS_DECLINED, $invitation->status);

        $target->refresh();
        $this->assertNull($target->alliance_id);
        $this->assertNull(
            AllianceMember::where('alliance_id', $alliance->id)->where('user_id', $target->id)->first()
        );
    }

    /**
     * Test that members without the invite permission cannot invite.
     */
    public function testInviteRequiresPermission(): void
    {
        $alliance = $this->makeAlliance();
        $officer = $this->makeOutsideUser();
        $target = $this->makeOutsideUser();

        // Add a plain (newcomer, no-rank) member — no invite permission.
        AllianceMember::create([
            'alliance_id' => $alliance->id,
            'user_id' => $officer->id,
            'rank_id' => null,
            'joined_at' => now(),
        ]);

        $this->expectException(Exception::class);
        resolve(AllianceService::class)->inviteToAlliance($officer->id, $alliance->id, $target->id);
    }

    /**
     * Test that a rank can be granted the invite_users permission via bitmask 1024.
     */
    public function testInvitePermissionBitmask1024(): void
    {
        $alliance = $this->makeAlliance();
        $allianceService = resolve(AllianceService::class);

        $rank = $allianceService->createRank($alliance->id, 'Diplomat', [], $this->currentUserId);
        $allianceService->updateRankPermissions($alliance->id, [$rank->id => 1024], $this->currentUserId);

        $rank->refresh();
        $this->assertTrue($rank->hasPermission(AllianceRank::PERMISSION_INVITE_USERS));
    }

    /**
     * Test that duplicate pending invitations are rejected.
     */
    public function testDuplicatePendingInviteRejected(): void
    {
        $alliance = $this->makeAlliance();
        $target = $this->makeOutsideUser();
        $allianceService = resolve(AllianceService::class);

        $allianceService->inviteToAlliance($this->currentUserId, $alliance->id, $target->id);

        $this->expectException(Exception::class);
        $allianceService->inviteToAlliance($this->currentUserId, $alliance->id, $target->id);
    }

    /**
     * Test that allied players cannot be invited.
     */
    public function testInviteAlliedPlayerRejected(): void
    {
        $alliance = $this->makeAlliance();
        $otherAlliance = $this->makeOtherAlliance();
        $alliedUser = User::find($otherAlliance->founder_user_id);
        $this->assertNotNull($alliedUser);

        $this->expectException(Exception::class);
        resolve(AllianceService::class)->inviteToAlliance($this->currentUserId, $alliance->id, $alliedUser->id);
    }

    /**
     * Test that the leave-alliance cooldown blocks invitations.
     */
    public function testCooldownBlocksInvite(): void
    {
        $alliance = $this->makeAlliance();
        $target = $this->makeOutsideUser();

        $target->alliance_left_at = now();
        $target->save();

        $this->expectException(Exception::class);
        resolve(AllianceService::class)->inviteToAlliance($this->currentUserId, $alliance->id, $target->id);
    }

    /**
     * Create a second alliance (owned by a different user) for negative cases.
     */
    private function makeOtherAlliance(): Alliance
    {
        $owner = $this->makeOutsideUser();

        return resolve(AllianceService::class)->createAlliance(
            $owner->id,
            'OTH' . substr(md5((string) mt_rand()), 0, 5),
            'Other Alliance ' . substr(md5((string) rand()), 0, 8)
        );
    }

    /**
     * HTTP flow: founder invites via POST, target sees the banner and accepts.
     */
    public function testHttpInviteAcceptFlow(): void
    {
        $alliance = $this->makeAlliance();
        $target = $this->makeOutsideUser();

        // Founder sends the invitation through the form endpoint.
        $response = $this->post('/alliance/invite', [
            'username' => $target->username,
            '_token' => csrf_token(),
        ]);
        $response->assertRedirect(route('alliance.index'));
        $response->assertSessionHas('success');

        $this->assertTrue(
            AllianceInvitation::where('alliance_id', $alliance->id)
                ->where('user_id', $target->id)
                ->where('status', AllianceInvitation::STATUS_PENDING)
                ->exists()
        );

        // The invited player sees the banner on the alliance page.
        $this->actingAs($target);
        $page = $this->get('/alliance');
        $page->assertStatus(200);
        $page->assertSee('Alliance invitations');
        $page->assertSee($alliance->alliance_name);

        // Accept through the banner form.
        $invitationId = AllianceInvitation::where('alliance_id', $alliance->id)
            ->where('user_id', $target->id)
            ->value('id');

        $respond = $this->post('/alliance/invite/respond', [
            'invitation_id' => $invitationId,
            'action' => 'accept',
            '_token' => csrf_token(),
        ]);
        $respond->assertRedirect(route('alliance.index'));
        $respond->assertSessionHas('success');

        $target->refresh();
        $this->assertEquals($alliance->id, $target->alliance_id);
    }

    /**
     * HTTP: a member without the invite permission gets an error back.
     */
    public function testHttpInviteDeniedForMemberWithoutPermission(): void
    {
        $alliance = $this->makeAlliance();
        $officer = $this->makeOutsideUser();
        $target = $this->makeOutsideUser();

        AllianceMember::create([
            'alliance_id' => $alliance->id,
            'user_id' => $officer->id,
            'rank_id' => null,
            'joined_at' => now(),
        ]);
        $officer->alliance_id = $alliance->id;
        $officer->save();

        $this->actingAs($officer);
        $response = $this->post('/alliance/invite', [
            'username' => $target->username,
            '_token' => csrf_token(),
        ]);
        $response->assertRedirect(route('alliance.index'));
        $response->assertSessionHasErrors('error');

        $this->assertFalse(
            AllianceInvitation::where('alliance_id', $alliance->id)->where('user_id', $target->id)->exists()
        );
    }
}
