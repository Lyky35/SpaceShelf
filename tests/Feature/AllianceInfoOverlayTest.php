<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use OGame\Factories\PlayerServiceFactory;
use OGame\Models\Alliance;
use OGame\Models\AllianceHighscore;
use OGame\Models\AllianceMember;
use OGame\Models\User;
use OGame\Services\AllianceService;
use Tests\IsolatedAccountTestCase;

/**
 * Tests for the fork-original alliance info overlay window: the galaxy
 * tooltip's "Alliance Page" link for foreign alliances opens an in-game
 * overlay dialog (same mechanism as diplomacy/missile-attack) instead of a
 * new browser tab. Pins the fragment route and the absolute overlay URL the
 * galaxy ajax payload exposes for the JS.
 */
class AllianceInfoOverlayTest extends IsolatedAccountTestCase
{
    /**
     * @var int|null Alliance created during the current test (cleaned up in tearDown).
     */
    private ?int $createdAllianceId = null;

    /**
     * @var int|null Foreign alliance created during the current test (cleaned up in tearDown).
     */
    private ?int $foreignAllianceId = null;

    /**
     * @var array<int> Extra user IDs created by these tests (cleaned up in tearDown).
     */
    private static array $createdUserIds = [];

    /**
     * Remove alliance + user state created by these tests.
     */
    protected function tearDown(): void
    {
        foreach ([&$this->createdAllianceId, &$this->foreignAllianceId] as $allianceIdRef) {
            if ($allianceIdRef !== null) {
                AllianceMember::where('alliance_id', $allianceIdRef)->delete();
                AllianceHighscore::where('alliance_id', $allianceIdRef)->delete();
                Alliance::where('id', $allianceIdRef)->delete();
                $allianceIdRef = null;
            }
        }

        while (!empty(self::$createdUserIds)) {
            $userId = array_shift(self::$createdUserIds);
            User::where('id', $userId)->update(['alliance_id' => null]);
        }

        User::where('id', $this->currentUserId)->update(['alliance_id' => null]);

        parent::tearDown();
    }

    /**
     * The overlay route must render the alliance info fragment (not the
     * standalone full-page wrapper) with the alliance identity fields.
     */
    public function testOverlayRouteRendersAllianceInfoFragment(): void
    {
        $tag = 'OVL' . rand(1000, 9999);
        $alliance = resolve(AllianceService::class)->createAlliance($this->currentUserId, $tag, 'Overlay Info Alliance');
        $this->createdAllianceId = $alliance->id;

        $response = $this->get('/overlay/alliance/info/' . $alliance->id);

        $response->assertOk();
        $response->assertSee($tag);
        $response->assertSee('Overlay Info Alliance');
        // Fragment for the overlay dialog — must not carry the standalone page wrapper.
        $response->assertDontSee('<!DOCTYPE html>', false);
        // Self-contained: ships the BBCode parser used for the alliance text.
        $response->assertSee('buddyBBCodeParser');
    }

    /**
     * Unknown alliance ids must 404, mirroring the standalone info route.
     */
    public function testOverlayRouteReturns404ForUnknownAlliance(): void
    {
        $response = $this->get('/overlay/alliance/info/99999999');

        $response->assertNotFound();
    }

    /**
     * The galaxy ajax row for a foreign alliance player must expose the
     * absolute overlay URL the JS link uses (openOverlay only loads same-site
     * absolute URLs into the dialog).
     */
    public function testGalaxyPayloadExposesAbsoluteOverlayInfoLink(): void
    {
        $planet = $this->createForeignPlanet();
        $ownerId = $planet->getPlayer()?->getId();
        $this->assertNotNull($ownerId);
        self::$createdUserIds[] = $ownerId;

        // Foreign owner founds their own alliance (current user stays unallied).
        $foreignAlliance = resolve(AllianceService::class)->createAlliance($ownerId, 'FOR' . rand(1000, 9999), 'Foreign Overlay Alliance');
        $this->foreignAllianceId = $foreignAlliance->id;

        // The singleton PlayerServiceFactory cached this user's PlayerService
        // before the alliance existed (its User model is stale). Production
        // requests each get a fresh container, so force a reload to emulate a
        // real request boundary.
        resolve(PlayerServiceFactory::class)->make($ownerId, true);

        $this->get('/');
        $coordinates = $planet->getPlanetCoordinates();

        $response = $this->post('ajax/galaxy', [
            '_token' => csrf_token(),
            'galaxy' => $coordinates->galaxy,
            'system' => $coordinates->system,
        ]);

        $response->assertOk();

        $overlayLink = null;
        foreach ($response->json('system.galaxyContent') as $row) {
            if (($row['position'] ?? null) === $coordinates->position) {
                $overlayLink = $row['player']['actions']['alliance']['overlayInfoLink'] ?? null;
                break;
            }
        }

        $this->assertNotNull($overlayLink, 'Galaxy row missing alliance overlay link.');
        $this->assertSame(
            route('alliance.info.overlay', ['alliance_id' => $foreignAlliance->id]),
            $overlayLink
        );
    }

    /**
     * The fragment offers the apply button to a viewer who is not in an
     * alliance (target alliance open for applications).
     */
    public function testOverlayShowsApplyButtonForUnalliedViewer(): void
    {
        $foreignUser = User::factory()->create();
        self::$createdUserIds[] = $foreignUser->id;

        $alliance = resolve(AllianceService::class)->createAlliance($foreignUser->id, 'APP' . rand(1000, 9999), 'Apply Overlay Alliance');
        $this->createdAllianceId = $alliance->id;
        // create() does not hydrate columns absent from the insert attributes — reload.
        $alliance->refresh();
        $this->assertTrue((bool)$alliance->is_open, 'Test alliance must accept applications.');

        // Match the rendered button markup (escape=false: the id attribute
        // quotes must match the raw HTML), not the bare id — the fragment's
        // JS always contains the '#allianceInfoOverlayApplyBtn' selector string.
        $this->get('/overlay/alliance/info/' . $alliance->id)
            ->assertOk()
            ->assertSee('id="allianceInfoOverlayApplyBtn"', false);
    }

    /**
     * Control: an alliance member does not get the apply button.
     */
    public function testOverlayHidesApplyButtonForAllianceMember(): void
    {
        $foreignUser = User::factory()->create();
        self::$createdUserIds[] = $foreignUser->id;

        $alliance = resolve(AllianceService::class)->createAlliance($foreignUser->id, 'MEM' . rand(1000, 9999), 'Member Overlay Alliance');
        $this->createdAllianceId = $alliance->id;

        // Viewer joins the alliance directly (membership rows + user link).
        AllianceMember::create(['alliance_id' => $alliance->id, 'user_id' => $this->currentUserId]);
        $viewer = User::find($this->currentUserId);
        $this->assertNotNull($viewer);
        $viewer->alliance_id = $alliance->id;
        $viewer->save();

        // The singleton PlayerServiceFactory cached the viewer's PlayerService
        // (alliance_id null) during setUp; force a reload to emulate the fresh
        // container a real request would get.
        resolve(PlayerServiceFactory::class)->make($this->currentUserId, true);

        $this->get('/overlay/alliance/info/' . $alliance->id)
            ->assertOk()
            ->assertDontSee('id="allianceInfoOverlayApplyBtn"', false);
    }

    /**
     * The alliance highscore list must link alliance tags to the in-game
     * overlay window (same treatment as the galaxy tooltip), not a new tab.
     */
    public function testAllianceHighscoreListLinksToOverlayWindow(): void
    {
        $alliance = resolve(AllianceService::class)->createAlliance($this->currentUserId, 'HSA' . rand(1000, 9999), 'Highscore Overlay Alliance');
        $this->createdAllianceId = $alliance->id;

        AllianceHighscore::create([
            'alliance_id' => $alliance->id,
            'general' => 1000,
            'economy' => 1000,
            'research' => 1000,
            'military' => 1000,
            'general_rank' => 1,
            'economy_rank' => 1,
            'research_rank' => 1,
            'military_rank' => 1,
        ]);

        Cache::flush();

        $response = $this->post('ajax/highscore', [
            '_token' => csrf_token(),
            'category' => 2,
            'type' => 0,
            'page' => 1,
        ]);

        $response->assertOk();
        $response->assertSee('[' . $alliance->alliance_tag . ']', false);
        // Tag link points at the overlay fragment route with the overlay class.
        $response->assertSee(route('alliance.info.overlay', ['alliance_id' => $alliance->id]), false);
        $response->assertSee('class="overlay txt_link"', false);
    }

    /**
     * The player highscore list must link alliance tags to the overlay window
     * too (it used target="_ally", a popup window).
     */
    public function testPlayerHighscoreListLinksToOverlayWindow(): void
    {
        $alliance = resolve(AllianceService::class)->createAlliance($this->currentUserId, 'HSP' . rand(1000, 9999), 'Player Highscore Overlay');
        $this->createdAllianceId = $alliance->id;

        Cache::flush();

        // Focus the list on the current player's own row (the observer's
        // placeholder rank sits at the bottom of the list).
        $response = $this->post('ajax/highscore', [
            '_token' => csrf_token(),
            'category' => 1,
            'type' => 0,
            'searchRelId' => $this->currentUserId,
        ]);

        $response->assertOk();
        $response->assertSee('[' . $alliance->alliance_tag . ']', false);
        $response->assertSee(route('alliance.info.overlay', ['alliance_id' => $alliance->id]), false);
        $response->assertSee('class="overlay"', false);
    }
}
