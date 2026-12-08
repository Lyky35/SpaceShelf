<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OGame\Enums\CharacterClass;
use OGame\Factories\GameMissionFactory;
use OGame\Factories\PlanetServiceFactory;
use OGame\Factories\PlayerServiceFactory;
use OGame\GameMissions\BattleEngine\BattleEngine;
use OGame\GameMissions\BattleEngine\Models\AttackerFleet;
use OGame\GameMissions\BattleEngine\Models\BattleResult;
use OGame\GameMissions\BattleEngine\Models\DefenderFleet;
use OGame\GameMissions\BattleEngine\Models\DefenderFleetResult;
use OGame\GameMissions\BattleEngine\RustBattleEngine;
use OGame\GameObjects\Models\Units\UnitCollection;
use OGame\Models\Alliance;
use OGame\Models\AllianceMember;
use OGame\Models\BuildingQueue;
use OGame\Models\Enums\PlanetType;
use OGame\Models\FleetMission;
use OGame\Models\Planet;
use OGame\Models\Planet\Coordinate;
use OGame\Models\Resources;
use OGame\Models\User;
use OGame\Services\AllianceClassService;
use OGame\Services\AllianceService;
use OGame\Services\AllianceSystemService;
use OGame\Services\FleetMissionService;
use OGame\Services\ObjectService;
use OGame\Services\SettingsService;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\IsolatedAccountTestCase;

class AllianceClassTest extends IsolatedAccountTestCase
{
    private Alliance $alliance;
    private AllianceClassService $classes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classes = app(AllianceClassService::class);
        $this->alliance = app(AllianceService::class)->createAlliance($this->currentUserId, 'AC' . Str::random(5), 'Class ' . Str::random(10));
        $this->alliance->created_at = now()->subDays(14);
        $this->alliance->save();
        User::whereKey($this->currentUserId)->update(['dark_matter' => 2000000]);
    }

    private function data(string $action = 'free', int $class = 2): array
    {
        $fresh = $this->alliance->fresh();
        $this->assertNotNull($fresh);
        return ['request_id' => (string) Str::uuid(), 'action' => $action, 'class_id' => $class,
            'alliance_id' => $this->alliance->id, 'revision' => (int) $fresh->class_revision];
    }

    private function select(int $class = 2): void
    {
        $this->classes->operate($this->currentUserId, $this->data('free', $class));
    }

    private function reject(callable $operation, int $status): void
    {
        try {
            $operation();
            $this->fail('The operation should have been rejected');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }

    public function testFreeSelectionAtFourteenDayBoundary(): void
    {
        $this->alliance->created_at = now()->subDays(14)->addSecond();
        $this->alliance->save();
        $data = $this->data();
        $this->reject(fn () => $this->classes->operate($this->currentUserId, $data), 409);
        $this->travel(1)->seconds();
        $this->classes->operate($this->currentUserId, $data);
        $fresh = $this->alliance->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame(2, $fresh->alliance_class);
        $user = User::find($this->currentUserId);
        $this->assertNotNull($user);
        $this->assertSame(2000000, $user->dark_matter);
        $this->assertSame(0, DB::table('dark_matter_transactions')->where('user_id', $this->currentUserId)->where('type', 'alliance_class')->count());
    }

    public function testCooldownAndIdempotentPayment(): void
    {
        $this->select();
        $data = $this->data('buy_use', 1);
        $this->travel(299)->seconds();
        $this->reject(fn () => $this->classes->operate($this->currentUserId, $data), 409);
        $this->travel(1)->seconds();
        $first = $this->classes->operate($this->currentUserId, $data);
        $this->assertSame($first, $this->classes->operate($this->currentUserId, $data));
        $user = User::find($this->currentUserId);
        $this->assertNotNull($user);
        $this->assertSame(1500000, $user->dark_matter);
        $this->assertSame(1, DB::table('dark_matter_transactions')->where('user_id', $this->currentUserId)->where('type', 'alliance_class')->count());
        $data['class_id'] = 3;
        $this->reject(fn () => $this->classes->operate($this->currentUserId, $data), 409);
    }

    public function testEarlyPaidSelectionConsumesFreeEligibility(): void
    {
        $this->alliance->created_at = now();
        $this->alliance->save();
        $this->classes->operate($this->currentUserId, $this->data('buy_use', 3));
        $this->travel(15)->days();
        $this->reject(fn () => $this->classes->operate($this->currentUserId, $this->data('free', 1)), 409);
    }

    public function testItemPurchaseUseAndSameClassRejection(): void
    {
        $this->select();
        $buy = $this->data('buy', 3);
        $this->classes->operate($this->currentUserId, $buy);
        $this->classes->operate($this->currentUserId, $buy);
        $this->assertDatabaseHas('alliance_class_items', ['user_id' => $this->currentUserId, 'class_id' => 3, 'quantity' => 1]);
        $this->travel(300)->seconds();
        $this->classes->operate($this->currentUserId, $this->data('use', 3));
        $this->assertDatabaseHas('alliance_class_items', ['user_id' => $this->currentUserId, 'class_id' => 3, 'quantity' => 0]);
        $this->reject(fn () => $this->classes->operate($this->currentUserId, $this->data('buy_use', 3)), 409);
        $user = User::find($this->currentUserId);
        $this->assertNotNull($user);
        $this->assertSame(1500000, $user->dark_matter);
    }

    public function testInsufficientBalanceDoesNotChangeClassOrWriteReceipt(): void
    {
        User::whereKey($this->currentUserId)->update(['dark_matter' => 499999]);
        $this->reject(fn () => $this->classes->operate($this->currentUserId, $this->data('buy_use')), 422);
        $this->assertNull($this->alliance->fresh()?->alliance_class);
        $this->assertSame(0, DB::table('alliance_class_operations')->where('user_id', $this->currentUserId)->count());
        $user = User::find($this->currentUserId);
        $this->assertNotNull($user);
        $this->assertSame(499999, $user->dark_matter);
    }

    public function testPermissionsVacationAndStaleVersion(): void
    {
        $user = $this->createUser();
        $user->alliance_id = $this->alliance->id;
        $this->classes->saveMembership($user);
        AllianceMember::create(['user_id' => $user->id, 'alliance_id' => $this->alliance->id, 'joined_at' => now()]);
        $this->reject(fn () => $this->classes->operate($user->id, $this->data()), 403);
        User::whereKey($this->currentUserId)->update(['vacation_mode' => true]);
        $this->reject(fn () => $this->classes->operate($this->currentUserId, $this->data()), 403);
        User::whereKey($this->currentUserId)->update(['vacation_mode' => false]);
        $stale = $this->data('buy_use', 1);
        $this->select();
        $this->travel(300)->seconds();
        $this->reject(fn () => $this->classes->operate($this->currentUserId, $stale), 409);
    }

    public function testTraderProductionEnergyAndStorageAreReal(): void
    {
        $this->planetSetObjectLevel('metal_mine', 10);
        $this->planetSetObjectLevel('solar_plant', 20);
        $this->planetService->update();
        $base = $this->planetService->getObjectProductionIndex(ObjectService::getObjectByMachineName('metal_mine'), 10);
        $storage = $this->planetService->getBuildingMaxStorage('metal_store')->metal->get();
        $this->select();
        $planet = app(PlanetServiceFactory::class)->make($this->currentPlanetId, true);
        $this->assertNotNull($planet);
        $production = $planet->getObjectProductionIndex(ObjectService::getObjectByMachineName('metal_mine'), 10);
        $expected = floor(($base->mine->metal->get() + $base->planet_slot->metal->get()) * .05);
        $this->assertEquals($expected, $production->alliance_class->metal->get());
        $this->assertEquals($base->total->metal->get() + $expected, $production->total->metal->get());
        $energy = $planet->getObjectProductionIndex(ObjectService::getObjectByMachineName('solar_plant'), 20);
        $this->assertEquals(floor($energy->mine->energy->get() * .05), $energy->alliance_class->energy->get());
        $this->assertSame(0.0, $production->alliance_class->energy->get());
        $this->assertEquals(floor($storage * 1.1), $planet->getBuildingMaxStorage('metal_store')->metal->get());
    }

    public function testClassChangeSettlesOldProductionAndPreservesOverCapacityResources(): void
    {
        $this->planetSetObjectLevel('metal_mine', 5);
        $this->planetSetObjectLevel('solar_plant', 20);
        $this->planetService->update();
        $before = Planet::find($this->currentPlanetId);
        $this->assertNotNull($before);
        $this->travel(1)->hours();
        $this->select();
        $after = Planet::find($this->currentPlanetId);
        $this->assertNotNull($after);
        $this->assertEqualsWithDelta($before->metal + $before->metal_production, $after->metal, .01);
        $this->travel(1)->hours();
        $this->classes->operate($this->currentUserId, $this->data('buy_use', 1));
        $next = Planet::find($this->currentPlanetId);
        $this->assertNotNull($next);
        $this->assertEqualsWithDelta($after->metal + $after->metal_production, $next->metal, .01);
        DB::table('planets')->where('id', $this->currentPlanetId)->update(['metal' => 1000000]);
        $this->travel(300)->seconds();
        $this->classes->operate($this->currentUserId, $this->data('buy_use', 2));
        $this->travel(300)->seconds();
        $this->classes->operate($this->currentUserId, $this->data('buy_use', 3));
        $kept = Planet::find($this->currentPlanetId);
        $this->assertNotNull($kept);
        $this->assertEquals(1000000, $kept->metal);
    }

    public function testWarriorEffectiveTechStacksWithoutChangingResearch(): void
    {
        $this->playerSetResearchLevel('weapon_technology', 3);
        $this->playerSetResearchLevel('shielding_technology', 4);
        $this->playerSetResearchLevel('armor_technology', 5);
        User::whereKey($this->currentUserId)->update(['character_class' => CharacterClass::GENERAL->value]);
        $this->select(1);
        $player = app(PlayerServiceFactory::class)->make($this->currentUserId, true);
        $this->assertSame(6, $player->getEffectiveCombatLevel('weapon_technology'));
        $this->assertSame(7, $player->getEffectiveCombatLevel('shielding_technology'));
        $this->assertSame(8, $player->getEffectiveCombatLevel('armor_technology'));
        $this->assertSame(3, $player->getResearchLevel('weapon_technology'));
        $this->assertSame($player->getResearchLevel('espionage_technology') + 1, $player->getEffectiveEspionageLevel());
        $fighter = ObjectService::getUnitObjectByMachineName('light_fighter');
        $this->assertEquals($fighter->properties->attack->rawValue * 1.6, $fighter->properties->attack->calculate($player)->totalValue);
    }

    public function testTraderTransportSpeedAndMixedFleet(): void
    {
        $player = app(PlayerServiceFactory::class)->make($this->currentUserId, true);
        $cargo = ObjectService::getUnitObjectByMachineName('small_cargo');
        $fighter = ObjectService::getUnitObjectByMachineName('light_fighter');
        $before = $cargo->properties->speed->calculate($player)->totalValue;
        $fighterBefore = $fighter->properties->speed->calculate($player)->totalValue;
        $this->select(2);
        $after = $cargo->properties->speed->calculate($player)->totalValue;
        $this->assertGreaterThan($before, $after);
        $this->assertSame($fighterBefore, $fighter->properties->speed->calculate($player)->totalValue);
        $fleet = new UnitCollection();
        $fleet->addUnit($cargo, 10);
        $fleet->addUnit($fighter, 1);
        $this->assertEquals(min($after, $fighterBefore), $fleet->getSlowestUnitSpeed($player));
    }

    public function testWarriorDestinationAndResearcherExpeditionFactors(): void
    {
        $service = app(FleetMissionService::class);
        $this->select(1);
        $this->assertNotNull($this->secondPlanetService);
        $own = $this->secondPlanetService->getPlanetCoordinates();
        $this->assertSame(1.1, $service->allianceFlightFactor($this->planetService, $own, 3));
        $this->assertSame(1.0, $service->allianceFlightFactor($this->planetService, $own, 8, PlanetType::DebrisField));
        $foreign = $this->createForeignPlanet();
        $this->assertSame(1.0, $service->allianceFlightFactor($this->planetService, $foreign->getPlanetCoordinates(), 3));
        $this->travel(300)->seconds();
        $this->classes->operate($this->currentUserId, $this->data('buy_use', 3));
        $deep = new Coordinate($own->galaxy, $own->system, 16);
        $this->assertSame(1.1, $service->allianceFlightFactor($this->planetService, $deep, 15, PlanetType::DeepSpace));
        $this->assertSame(1.0, $service->allianceFlightFactor($this->planetService, $deep, 8, PlanetType::DebrisField));
    }

    public function testDepartureSnapshotSurvivesClassChange(): void
    {
        $this->select(2);
        $this->planetAddUnit('small_cargo', 2);
        $this->planetAddResources(new Resources(0, 0, 100000));
        $origin = app(PlanetServiceFactory::class)->make($this->currentPlanetId, true);
        $this->assertNotNull($origin);
        $units = new UnitCollection();
        $units->addUnit(ObjectService::getUnitObjectByMachineName('small_cargo'), 1);
        $service = app(FleetMissionService::class);
        $this->assertNotNull($this->secondPlanetService);
        $target = $this->secondPlanetService->getPlanetCoordinates();
        $mission = $service->createNewFromPlanet($origin, $target, PlanetType::Planet, 3, $units, new Resources(), 10);
        $snapshot = $mission->speed_snapshot;
        $this->assertNotEmpty($snapshot);
        $duration = $mission->time_arrival - $mission->time_departure;
        $this->travel(300)->seconds();
        $this->classes->operate($this->currentUserId, $this->data('buy_use', 3));
        $this->assertSame($duration, $service->calculateFleetMissionDuration($origin, $target, $units, GameMissionFactory::getMissionById(3, []), 10, PlanetType::Planet, $snapshot));
        $fresh = $mission->fresh();
        $this->assertNotNull($fresh);
        $this->assertEquals($mission->time_arrival, $fresh->time_arrival);
    }

    public function testLeavingRemovesBenefitsForCachedPlayerAndKeepsPurchasedItems(): void
    {
        $this->select(2);
        $this->classes->operate($this->currentUserId, $this->data('buy', 3));
        $cached = app(PlayerServiceFactory::class)->make($this->currentUserId, true);
        app(AllianceService::class)->disbandAlliance($this->alliance->id, $this->currentUserId);
        $this->assertNull($this->classes->forUser($cached->getUser()));
        $this->assertDatabaseHas('alliance_class_items', ['user_id' => $this->currentUserId, 'class_id' => 3, 'quantity' => 1]);
    }

    public function testSystemEspionageIsIdempotentAndRespectsProbeBudget(): void
    {
        $this->select(1);
        $foreign = $this->createForeignPlanet();
        $this->planetAddUnit('espionage_probe', 1);
        $this->planetAddResources(new Resources(0, 0, 100000));
        $coords = $foreign->getPlanetCoordinates();
        $data = ['request_id' => (string) Str::uuid(), 'action' => 'espionage', 'planet_id' => $this->currentPlanetId, 'galaxy' => $coords->galaxy, 'system' => $coords->system];
        $service = app(AllianceSystemService::class);
        $result = $service->execute($this->currentUserId, $data);
        $this->assertSame(1, $result['sent']);
        $this->assertSame($result, $service->execute($this->currentUserId, $data));
        $this->assertSame(1, FleetMission::where('user_id', $this->currentUserId)->where('mission_type', 6)->count());
        $planet = Planet::find($this->currentPlanetId);
        $this->assertNotNull($planet);
        $this->assertSame(0, $planet->espionage_probe);
    }

    public function testSystemPhalanxRequiresResearcherAndMoon(): void
    {
        $this->select(1);
        $coords = $this->planetService->getPlanetCoordinates();
        $data = ['request_id' => (string) Str::uuid(), 'action' => 'phalanx', 'planet_id' => $this->currentPlanetId, 'galaxy' => $coords->galaxy, 'system' => $coords->system];
        $this->reject(fn () => app(AllianceSystemService::class)->execute($this->currentUserId, $data), 403);
        $this->travel(300)->seconds();
        $this->classes->operate($this->currentUserId, $this->data('buy_use', 3));
        $this->reject(fn () => app(AllianceSystemService::class)->execute($this->currentUserId, $data), 422);
    }

    public function testClassRoutesRenderAndRejectInvalidInput(): void
    {
        $this->getJson('/alliance/classes/state')->assertOk()->assertJsonPath('price', 500000);
        $this->getJson('/ajax/alliance/classes')->assertOk()->assertSeeHtml('alliance-classes.js');
        $this->postJson('/alliance/classes/operate', $this->data() + ['_token' => csrf_token()])->assertOk();
        $this->postJson('/alliance/classes/operate', ['class_id' => 9, '_token' => csrf_token()])->assertStatus(422);
    }

    public function testSystemPhalanxChargesOnceAndExcludesMoons(): void
    {
        $this->select(3);
        $factory = app(PlanetServiceFactory::class);
        $moon = $factory->createMoonForPlanet($this->planetService, 2000000, 20);
        $moon->setObjectLevel(ObjectService::getObjectByMachineName('sensor_phalanx')->id, 20);
        $moon->addResources(new Resources(0, 0, 100000));
        $foreign = $this->createForeignPlanet();
        $coords = $foreign->getPlanetCoordinates();
        $this->planetAddUnit('small_cargo', 1);
        $this->planetAddResources(new Resources(0, 0, 100000));
        $units = new UnitCollection();
        $units->addUnit(ObjectService::getUnitObjectByMachineName('small_cargo'), 1);
        app(FleetMissionService::class)->createNewFromPlanet($this->planetService, $coords, PlanetType::Planet, 3, $units, new Resources(), 10);
        $data = ['request_id' => (string) Str::uuid(), 'action' => 'phalanx', 'planet_id' => $moon->getPlanetId(), 'galaxy' => $coords->galaxy, 'system' => $coords->system];
        $moonPlanet = Planet::find($moon->getPlanetId());
        $this->assertNotNull($moonPlanet);
        $before = $moonPlanet->deuterium;
        $service = app(AllianceSystemService::class);
        $result = $service->execute($this->currentUserId, $data);
        $this->assertSame(40000, $result['scan_cost']);
        $this->assertSame(1, $result['fleet_count']);
        $this->assertSame($result, $service->execute($this->currentUserId, $data));
        $charged = Planet::find($moon->getPlanetId());
        $this->assertNotNull($charged);
        $this->assertEquals($before - 40000, $charged->deuterium);
        DB::table('planets')->where('id', $moon->getPlanetId())->update(['deuterium' => 39999]);
        $data['request_id'] = (string) Str::uuid();
        $this->reject(fn () => $service->execute($this->currentUserId, $data), 422);
        $unchanged = Planet::find($moon->getPlanetId());
        $this->assertNotNull($unchanged);
        $this->assertEquals(39999, $unchanged->deuterium);
        $data['galaxy'] = $coords->galaxy + 1;
        $this->reject(fn () => $service->execute($this->currentUserId, $data), 422);
    }

    public function testResearcherColonisationStacksAndDoesNotChangeExistingBodies(): void
    {
        $player = app(PlayerServiceFactory::class)->make($this->currentUserId, true);
        $factory = app(PlanetServiceFactory::class);
        $setup = new ReflectionMethod($factory, 'setupPlanetProperties');
        $base = new Planet();
        $base->user_id = $this->currentUserId;
        $base->planet = 8;
        mt_srand(123456);
        $setup->invoke($factory, $base, false, $player);
        $oldFieldsPlanet = Planet::find($this->currentPlanetId);
        $this->assertNotNull($oldFieldsPlanet);
        $oldFields = $oldFieldsPlanet->field_max;
        User::whereKey($this->currentUserId)->update(['character_class' => CharacterClass::DISCOVERER->value]);
        $this->select(3);
        $player = app(PlayerServiceFactory::class)->make($this->currentUserId, true);
        $colony = new Planet();
        $colony->user_id = $this->currentUserId;
        $colony->planet = 8;
        mt_srand(123456);
        $setup->invoke($factory, $colony, false, $player);
        $this->assertSame((int) ($base->field_max * 1.15), $colony->field_max);
        $stillOld = Planet::find($this->currentPlanetId);
        $this->assertNotNull($stillOld);
        $this->assertSame($oldFields, $stillOld->field_max);
        $moon = $factory->createMoonForPlanet($this->planetService, 2000000, 20, 20);
        $moonPlanet = Planet::find($moon->getPlanetId());
        $this->assertNotNull($moonPlanet);
        $this->assertSame(1, $moonPlanet->field_max);
    }

    public function testJoiningAndKickingSettleMemberResourcesAndMoonStorage(): void
    {
        $this->select(2);
        $user = $this->createUser();
        $player = app(PlayerServiceFactory::class)->make($user->id, true);
        $planet = $player->planets->current();
        $planet->setObjectLevel(ObjectService::getObjectByMachineName('metal_mine')->id, 5);
        $planet->setObjectLevel(ObjectService::getObjectByMachineName('solar_plant')->id, 20);
        $planet->update();
        $moon = app(PlanetServiceFactory::class)->createMoonForPlanet($planet, 2000000, 20);
        $moon->updateResourceStorageStats();
        $moonBefore = Planet::find($moon->getPlanetId());
        $this->assertNotNull($moonBefore);
        $baseStorage = $moonBefore->metal_max;
        $before = Planet::find($planet->getPlanetId());
        $this->assertNotNull($before);
        $this->travel(1)->hours();
        $application = app(AllianceService::class)->applyToAlliance($user->id, $this->alliance->id, 'join');
        app(AllianceService::class)->acceptApplication($application->id, $this->currentUserId);
        $joined = Planet::find($planet->getPlanetId());
        $this->assertNotNull($joined);
        $this->assertEqualsWithDelta($before->metal + $before->metal_production, $joined->metal, .01);
        $moonJoined = Planet::find($moon->getPlanetId());
        $this->assertNotNull($moonJoined);
        $this->assertEquals(floor($baseStorage * 1.1), $moonJoined->metal_max);
        $this->travel(1)->hours();
        app(AllianceService::class)->kickMember($this->alliance->id, $user->id, $this->currentUserId);
        $after = Planet::find($planet->getPlanetId());
        $this->assertNotNull($after);
        $this->assertEqualsWithDelta($joined->metal + $joined->metal_production, $after->metal, .01);
        $this->assertNull($after->alliance_class);
        $moonAfter = Planet::find($moon->getPlanetId());
        $this->assertNotNull($moonAfter);
        $this->assertEquals($baseStorage, $moonAfter->metal_max);
    }

    public function testSystemEspionageSkipsVacation(): void
    {
        $this->select(1);
        $foreign = $this->createForeignPlanet();
        $coords = $foreign->getPlanetCoordinates();
        $foreignOwner = $foreign->getPlayer();
        $this->assertNotNull($foreignOwner);
        User::whereKey($foreignOwner->getId())->update(['vacation_mode' => true]);
        $this->planetAddUnit('espionage_probe', 10);
        $this->planetAddResources(new Resources(0, 0, 100000));
        $data = ['request_id' => (string) Str::uuid(), 'action' => 'espionage', 'planet_id' => $this->currentPlanetId, 'galaxy' => $coords->galaxy, 'system' => $coords->system];
        $result = app(AllianceSystemService::class)->execute($this->currentUserId, $data);
        $this->assertSame(0, $result['sent']);
        $planet = Planet::find($this->currentPlanetId);
        $this->assertNotNull($planet);
        $this->assertSame(10, $planet->espionage_probe);
        $this->assertFalse($result['results'][0]['success']);
    }

    public function testRustInputUsesEachDefendingOwnersEffectiveTech(): void
    {
        $this->select(1);
        User::whereKey($this->currentUserId)->update(['character_class' => CharacterClass::GENERAL->value]);
        $player = app(PlayerServiceFactory::class)->make($this->currentUserId, true);
        $foreign = $this->createForeignPlanet();
        $fighter = ObjectService::getUnitObjectByMachineName('light_fighter');
        $units = new UnitCollection();
        $units->addUnit($fighter, 1);
        $attacker = new AttackerFleet();
        $attacker->units = $units;
        $attacker->player = $player;
        $attacker->fleetMissionId = 10;
        $attacker->ownerId = $player->getId();
        $defenders = [];
        $result = new BattleResult();
        $foreignOwner = $foreign->getPlayer();
        $this->assertNotNull($foreignOwner);
        foreach ([$foreignOwner, $player] as $i => $owner) {
            $fleet = new DefenderFleet();
            $fleet->units = $units;
            $fleet->player = $owner;
            $fleet->fleetMissionId = $i;
            $fleet->ownerId = $owner->getId();
            $defenders[] = $fleet;
            $result->defenderFleetResults[] = new DefenderFleetResult($i, $owner->getId(), $units);
        }
        // Verify the data contract handed to Rust only; the dynamic library
        // this machine cannot run does not need to be loaded or recompiled.
        $reflection = new ReflectionClass(RustBattleEngine::class);
        $engine = $reflection->newInstanceWithoutConstructor();
        (new ReflectionMethod(BattleEngine::class, '__construct'))
            ->invoke($engine, [$attacker], $foreign, $defenders, app(SettingsService::class));
        $input = $reflection->getMethod('prepareBattleInput')->invoke($engine, $result);
        $ownAttack = $fighter->properties->attack->calculate($player)->totalValue;
        $foreignAttack = $fighter->properties->attack->calculate($foreignOwner)->totalValue;
        $this->assertEquals($ownAttack, $input['attacker_fleets'][0]->units->{$fighter->id}->attack_power);
        $this->assertEquals($foreignAttack, $input['defender_fleets'][0]->units->{$fighter->id}->attack_power);
        $this->assertEquals($ownAttack, $input['defender_fleets'][1]->units->{$fighter->id}->attack_power);
        $this->assertGreaterThan($foreignAttack, $ownAttack);
    }

    public function testExplicitSettlementTimeDoesNotFinishLaterBuildings(): void
    {
        $at = (int) now()->timestamp + 5;
        $queue = new BuildingQueue();
        $queue->planet_id = $this->currentPlanetId;
        $queue->object_id = ObjectService::getObjectByMachineName('metal_mine')->id;
        $queue->object_level_target = 1;
        $queue->time_start = (int) now()->timestamp;
        $queue->time_end = (int) now()->timestamp + 10;
        $queue->building = 1;
        $queue->processed = 0;
        $queue->canceled = 0;
        $queue->save();
        $this->travel(20)->seconds();
        $this->planetService->update($at);
        $first = $queue->fresh();
        $this->assertNotNull($first);
        $this->assertSame(0, $first->processed);
        $planet = Planet::find($this->currentPlanetId);
        $this->assertNotNull($planet);
        $this->assertEquals($at, $planet->time_last_update);
        $this->planetService->update();
        $second = $queue->fresh();
        $this->assertNotNull($second);
        $this->assertSame(1, $second->processed);
    }

    public function testFounderDeletionClearsSurvivingMembersProductionSnapshot(): void
    {
        $this->select(2);
        $user = $this->createUser();
        $application = app(AllianceService::class)->applyToAlliance($user->id, $this->alliance->id, 'join');
        app(AllianceService::class)->acceptApplication($application->id, $this->currentUserId);
        $memberPlanet = Planet::where('user_id', $user->id)->first();
        $this->assertNotNull($memberPlanet);
        $this->assertSame(2, (int) $memberPlanet->alliance_class);
        app(PlayerServiceFactory::class)->make($this->currentUserId, true)->delete();
        $freshUser = $user->fresh();
        $this->assertNotNull($freshUser);
        $this->assertNull($freshUser->alliance_id);
        $this->assertSame(0, Planet::where('user_id', $user->id)->whereNotNull('alliance_class')->count());
    }

    public function testSystemEspionageDoesNotExceedFleetSlots(): void
    {
        $this->select(1);
        $this->playerSetResearchLevel('computer_technology', 0);
        $this->planetAddUnit('small_cargo', 1);
        $this->planetAddUnit('espionage_probe', 10);
        $this->planetAddResources(new Resources(0, 0, 100000));
        $units = new UnitCollection();
        $units->addUnit(ObjectService::getUnitObjectByMachineName('small_cargo'), 1);
        $this->assertNotNull($this->secondPlanetService);
        app(FleetMissionService::class)->createNewFromPlanet($this->planetService, $this->secondPlanetService->getPlanetCoordinates(), PlanetType::Planet, 3, $units, new Resources(), 10);
        $foreign = $this->createForeignPlanet();
        $coords = $foreign->getPlanetCoordinates();
        $data = ['request_id' => (string) Str::uuid(), 'action' => 'espionage', 'planet_id' => $this->currentPlanetId, 'galaxy' => $coords->galaxy, 'system' => $coords->system];
        $result = app(AllianceSystemService::class)->execute($this->currentUserId, $data);
        $this->assertSame(0, $result['sent']);
        $planet = Planet::find($this->currentPlanetId);
        $this->assertNotNull($planet);
        $this->assertSame(10, $planet->espionage_probe);
        $this->assertSame(0, FleetMission::where('user_id', $this->currentUserId)->where('mission_type', 6)->count());
    }
}
