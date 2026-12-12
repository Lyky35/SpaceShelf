<?php

namespace Tests\Feature\Admin;

use Illuminate\Support\Facades\DB;
use OGame\Services\SettingsService;
use Tests\IsolatedAccountTestCase;

/**
 * The defense repair rate — the chance each destroyed defense is rebuilt for
 * free after a battle (vanilla: 70%) — must be visible and adjustable on the
 * admin server-settings page, and the update route must clamp it into 0..100.
 */
class ServerSettingsDefenseRepairTest extends IsolatedAccountTestCase
{
    /**
     * Fields the update route reads without a request-level default. The real
     * admin form always submits them; a partial POST would otherwise write
     * null into SettingsService::set() and blow up on the typed parameter.
     */
    private function fullSettingsPayload(array $overrides = []): array
    {
        return array_merge([
            'fleet_speed_war' => 10,
            'fleet_speed_holding' => 10,
            'fleet_speed_peaceful' => 10,
            'economy_speed' => 8,
            'research_speed' => 1,
            'basic_income_metal' => 0,
            'basic_income_crystal' => 0,
            'basic_income_deuterium' => 0,
            'basic_income_energy' => 0,
            'registration_planet_amount' => $this->userPlanetAmount,
            'planet_fields_bonus' => 0,
            'dark_matter_bonus' => 0,
            'debris_field_from_ships' => 30,
            'debris_field_from_defense' => 0,
            'maximum_moon_chance' => 20,
            'number_of_galaxies' => 5,
            'battle_engine' => 'rust',
        ], $overrides, [
            '_token' => csrf_token(),
        ]);
    }

    /**
     * The settings page renders the repair-rate select with the currently
     * stored rate pre-selected and no other option selected.
     */
    public function testIndexPageShowsDefenseRepairRateSelect(): void
    {
        $admin = auth()->user();
        $this->assertNotNull($admin);
        $this->artisan('spaceshelf:admin:assign-role', ['username' => $admin->username]);

        $this->withSettingsRepairRate(85);

        $response = $this->get(route('admin.serversettings.index'));

        $response->assertOk();
        $response->assertSeeHtml('name="defense_repair_rate"');
        $response->assertSeeHtml('value="85" selected');
        $response->assertDontSeeHtml('value="70" selected');
        $response->assertDontSeeHtml('value="100" selected');
    }

    /**
     * Submitting the form persists the chosen rate.
     */
    public function testUpdatePersistsDefenseRepairRate(): void
    {
        $admin = auth()->user();
        $this->assertNotNull($admin);
        $this->artisan('spaceshelf:admin:assign-role', ['username' => $admin->username]);

        $response = $this->post(
            route('admin.serversettings.update'),
            $this->fullSettingsPayload(['defense_repair_rate' => 50])
        );

        $response->assertRedirect(route('admin.serversettings.index'));
        $this->assertSame('50', $this->storedRepairRate());
    }

    /**
     * Out-of-range submissions clamp into 0..100 instead of poisoning the
     * battle engine's repair dice.
     */
    public function testUpdateClampsDefenseRepairRateIntoRange(): void
    {
        $admin = auth()->user();
        $this->assertNotNull($admin);
        $this->artisan('spaceshelf:admin:assign-role', ['username' => $admin->username]);

        $this->post(
            route('admin.serversettings.update'),
            $this->fullSettingsPayload(['defense_repair_rate' => 150])
        );
        $this->assertSame('100', $this->storedRepairRate());

        $this->post(
            route('admin.serversettings.update'),
            $this->fullSettingsPayload(['defense_repair_rate' => -5])
        );
        $this->assertSame('0', $this->storedRepairRate());
    }

    /**
     * Write the repair-rate setting through the service, the same path the
     * settings page itself uses.
     */
    private function withSettingsRepairRate(int $rate): void
    {
        resolve(SettingsService::class)->set('defense_repair_rate', $rate);
    }

    private function storedRepairRate(): string|null
    {
        return DB::table('settings')->where('key', 'defense_repair_rate')->value('value');
    }
}
