<?php

namespace Tests\Feature;

use OGame\Models\DiplomacyState;
use OGame\Models\Message;
use OGame\Services\AllianceService;
use OGame\Services\DiplomacyService;
use OGame\Services\PlanetService;
use Tests\IsolatedAccountTestCase;

/**
 * Tests for the fork-original galaxy diplomacy window (icon overlay + the
 * declaration POST). Best-effort design, NOT a documented vanilla mechanic.
 */
class GalaxyDiplomacyTest extends IsolatedAccountTestCase
{
    /**
     * @return array{PlanetService, int} Foreign target planet + owner id.
     */
    private function foreignTarget(): array
    {
        $planet = $this->createForeignPlanet();
        $ownerId = $planet->getPlayer()?->getId();
        $this->assertNotNull($ownerId);

        return [$planet, $ownerId];
    }

    private function overlayUrl(PlanetService $planet): string
    {
        $coords = $planet->getPlanetCoordinates();

        return route('galaxy.diplomacy.overlay', [
            'galaxy' => $coords->galaxy,
            'system' => $coords->system,
            'position' => $coords->position,
            'type' => 1,
        ]);
    }

    /**
     * Join the foreign user into the current user's alliance.
     */
    private function makeAllianceMates(int $otherUserId): void
    {
        $allianceService = resolve(AllianceService::class);
        $alliance = $allianceService->createAlliance($this->currentUserId, 'GDX' . rand(1000, 9999), 'Galaxy Diplomacy Alliance');

        $member = \OGame\Models\AllianceMember::create(['alliance_id' => $alliance->id, 'user_id' => $otherUserId]);
        $this->assertNotNull($member);
        $user = \OGame\Models\User::find($otherUserId);
        $this->assertNotNull($user);
        $user->alliance_id = $alliance->id;
        $user->save();
    }

    /**
     * Test that a neutral target shows the state and the declare action.
     */
    public function testOverlayShowsNeutralWithDeclareOption(): void
    {
        [$planet] = $this->foreignTarget();

        $response = $this->get($this->overlayUrl($planet));
        $response->assertStatus(200);
        $response->assertSee('Neutral');
        $response->assertSee('Declare war');
    }

    /**
     * Test that an at-war target shows the locked state and no actions.
     */
    public function testOverlayShowsLockedWarState(): void
    {
        [$planet, $ownerId] = $this->foreignTarget();
        resolve(DiplomacyService::class)->declareWar($this->currentUserId, $ownerId);

        $response = $this->get($this->overlayUrl($planet));
        $response->assertStatus(200);
        $response->assertSee('At war until');
        $response->assertDontSee('Declare war');
    }

    /**
     * Test that alliance mates see the blue "Part of Alliance" notice.
     */
    public function testOverlayShowsPartOfAlliance(): void
    {
        [$planet, $ownerId] = $this->foreignTarget();
        $this->makeAllianceMates($ownerId);

        $response = $this->get($this->overlayUrl($planet));
        $response->assertStatus(200);
        $response->assertSee('Part of Alliance');
        $response->assertDontSee('Declare war');
    }

    /**
     * Test that the overlay rejects one's own planet.
     */
    public function testOverlayRejectsOwnPlanet(): void
    {
        $response = $this->get($this->overlayUrl($this->planetService));
        $response->assertStatus(200);
        $response->assertSee('cannot declare war on yourself', false);
    }

    /**
     * Test declaring war via the AJAX endpoint creates the state and
     * messages for both parties.
     */
    public function testDeclareWarViaEndpoint(): void
    {
        [$planet, $ownerId] = $this->foreignTarget();
        $coords = $planet->getPlanetCoordinates();

        $response = $this->post(route('galaxy.diplomacy.set'), [
            'galaxy' => $coords->galaxy,
            'system' => $coords->system,
            'position' => $coords->position,
            'type' => 1,
            '_token' => csrf_token(),
        ]);

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);

        $row = DiplomacyState::where('state', DiplomacyState::STATE_WAR)->first();
        $this->assertNotNull($row);
        $this->assertEquals($this->currentUserId, $row->declared_by_user_id);

        $this->assertTrue(Message::where('user_id', $this->currentUserId)->where('key', 'war_declared')->exists());
        $this->assertTrue(Message::where('user_id', $ownerId)->where('key', 'war_declared')->exists());
    }

    /**
     * Test that declaring war on an alliance mate is rejected.
     */
    public function testDeclareWarRejectedForAllianceMate(): void
    {
        [$planet, $ownerId] = $this->foreignTarget();
        $this->makeAllianceMates($ownerId);
        $coords = $planet->getPlanetCoordinates();

        $response = $this->post(route('galaxy.diplomacy.set'), [
            'galaxy' => $coords->galaxy,
            'system' => $coords->system,
            'position' => $coords->position,
            'type' => 1,
            '_token' => csrf_token(),
        ]);

        $response->assertStatus(403);
        $response->assertJson(['success' => false]);
        $this->assertSame(0, DiplomacyState::where('state', DiplomacyState::STATE_WAR)->count());
    }

    /**
     * Test that a second declaration during an active war is rejected
     * (wars are locked for their full duration).
     */
    public function testDeclareWarRejectedWhileAlreadyAtWar(): void
    {
        [$planet, $ownerId] = $this->foreignTarget();
        resolve(DiplomacyService::class)->declareWar($this->currentUserId, $ownerId);
        $coords = $planet->getPlanetCoordinates();

        $response = $this->post(route('galaxy.diplomacy.set'), [
            'galaxy' => $coords->galaxy,
            'system' => $coords->system,
            'position' => $coords->position,
            'type' => 1,
            '_token' => csrf_token(),
        ]);

        $response->assertStatus(400);
        $response->assertJson(['success' => false]);
    }

    /**
     * Test that self-targeting via the endpoint is rejected.
     */
    public function testDeclareWarOnSelfRejected(): void
    {
        $coords = $this->planetService->getPlanetCoordinates();

        $response = $this->post(route('galaxy.diplomacy.set'), [
            'galaxy' => $coords->galaxy,
            'system' => $coords->system,
            'position' => $coords->position,
            'type' => 1,
            '_token' => csrf_token(),
        ]);

        $response->assertStatus(400);
        $response->assertJson(['success' => false]);
    }

    /**
     * Test that the galaxy row payload exposes the diplomacy icon link for
     * foreign planets.
     */
    public function testGalaxyRowExposesDiplomacyLink(): void
    {
        [$planet] = $this->foreignTarget();
        $coords = $planet->getPlanetCoordinates();

        $response = $this->post(route('galaxy.ajax'), [
            'galaxy' => $coords->galaxy,
            'system' => $coords->system,
        ]);

        $response->assertStatus(200);
        $response->assertSee('diplomacyLink');
        $response->assertSee('canDiplomacy');
    }
}
