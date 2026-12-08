<?php

namespace Tests\Unit;

use OGame\Services\ObjectService;
use Tests\UnitTestCase;

/**
 * Unit tests for AttackPropertyService, covering the SpaceShelf balance tweaks
 * that let laser defense towers benefit from laser technology research
 * (+10% of base attack per research level), cruisers/ion cannons benefit from
 * ion technology research and bombers/plasma turrets benefit from plasma
 * technology research (+1% of base attack per research level each), all on
 * top of the weapon technology bonus.
 */
class AttackPropertyServiceTest extends UnitTestCase
{
    public function testLaserTowerAttackScalesWithLaserTechnology(): void
    {
        $this->createAndSetUserTechModel([]);
        $lightLaser = ObjectService::getUnitObjectByMachineName('light_laser');

        $this->playerService->setResearchLevel('weapon_technology', 0, false);

        // Base attack is 100 at laser technology level 0.
        $this->playerService->setResearchLevel('laser_technology', 0, false);
        $this->assertEquals(100, $lightLaser->properties->attack->calculate($this->playerService)->totalValue);

        // Level 3: 100 + intdiv(100 * 30, 100) = 130.
        $this->playerService->setResearchLevel('laser_technology', 3, false);
        $this->assertEquals(130, $lightLaser->properties->attack->calculate($this->playerService)->totalValue);

        // Level 5: 100 + 50 = 150.
        $this->playerService->setResearchLevel('laser_technology', 5, false);
        $this->assertEquals(150, $lightLaser->properties->attack->calculate($this->playerService)->totalValue);

        // Level 10: 100 + 100 = 200.
        $this->playerService->setResearchLevel('laser_technology', 10, false);
        $this->assertEquals(200, $lightLaser->properties->attack->calculate($this->playerService)->totalValue);
    }

    public function testHeavyLaserTowerAttackScalesWithLaserTechnology(): void
    {
        $this->createAndSetUserTechModel([]);
        $heavyLaser = ObjectService::getUnitObjectByMachineName('heavy_laser');

        $this->playerService->setResearchLevel('weapon_technology', 0, false);
        $this->playerService->setResearchLevel('laser_technology', 7, false);

        // Base attack 250 + intdiv(250 * 70, 100) = 250 + 175 = 425.
        $this->assertEquals(425, $heavyLaser->properties->attack->calculate($this->playerService)->totalValue);
    }

    public function testLaserTechnologyStacksWithWeaponTechnologyOnLaserTowers(): void
    {
        $this->createAndSetUserTechModel([]);
        $lightLaser = ObjectService::getUnitObjectByMachineName('light_laser');

        // Weapon tech gives 50%, laser tech another 50% → +100% of base: 100 + 100 = 200.
        $this->playerService->setResearchLevel('weapon_technology', 5, false);
        $this->playerService->setResearchLevel('laser_technology', 5, false);
        $this->assertEquals(200, $lightLaser->properties->attack->calculate($this->playerService)->totalValue);
    }

    public function testLaserTechnologyDoesNotAffectNonLaserUnits(): void
    {
        $this->createAndSetUserTechModel([]);
        $rocketLauncher = ObjectService::getUnitObjectByMachineName('rocket_launcher');
        $plasmaTurret = ObjectService::getUnitObjectByMachineName('plasma_turret');

        // Laser technology must not change other defense units' attack.
        $this->playerService->setResearchLevel('weapon_technology', 0, false);
        $this->playerService->setResearchLevel('laser_technology', 10, false);

        $this->assertEquals(80, $rocketLauncher->properties->attack->calculate($this->playerService)->totalValue);
        $this->assertEquals(3000, $plasmaTurret->properties->attack->calculate($this->playerService)->totalValue);

        // Weapon technology bonus still applies to them as normal.
        $this->playerService->setResearchLevel('weapon_technology', 2, false);
        $this->assertEquals(96, $rocketLauncher->properties->attack->calculate($this->playerService)->totalValue);
    }

    public function testCruiserAttackScalesWithIonTechnology(): void
    {
        $this->createAndSetUserTechModel([]);
        $cruiser = ObjectService::getUnitObjectByMachineName('cruiser');

        $this->playerService->setResearchLevel('weapon_technology', 0, false);

        // Base attack is 400 at ion technology level 0.
        $this->playerService->setResearchLevel('ion_technology', 0, false);
        $this->assertEquals(400, $cruiser->properties->attack->calculate($this->playerService)->totalValue);

        // Level 5: 400 + intdiv(400 * 5, 100) = 420.
        $this->playerService->setResearchLevel('ion_technology', 5, false);
        $this->assertEquals(420, $cruiser->properties->attack->calculate($this->playerService)->totalValue);

        // Level 10: 400 + 40 = 440.
        $this->playerService->setResearchLevel('ion_technology', 10, false);
        $this->assertEquals(440, $cruiser->properties->attack->calculate($this->playerService)->totalValue);
    }

    public function testIonCannonAttackScalesWithIonTechnology(): void
    {
        $this->createAndSetUserTechModel([]);
        $ionCannon = ObjectService::getUnitObjectByMachineName('ion_cannon');

        $this->playerService->setResearchLevel('weapon_technology', 0, false);

        // Base attack is 150 at ion technology level 0.
        $this->playerService->setResearchLevel('ion_technology', 0, false);
        $this->assertEquals(150, $ionCannon->properties->attack->calculate($this->playerService)->totalValue);

        // Level 4: 150 + intdiv(150 * 4, 100) = 156.
        $this->playerService->setResearchLevel('ion_technology', 4, false);
        $this->assertEquals(156, $ionCannon->properties->attack->calculate($this->playerService)->totalValue);

        // Level 10: 150 + 15 = 165.
        $this->playerService->setResearchLevel('ion_technology', 10, false);
        $this->assertEquals(165, $ionCannon->properties->attack->calculate($this->playerService)->totalValue);
    }

    public function testIonTechnologyStacksWithWeaponTechnologyOnCruisers(): void
    {
        $this->createAndSetUserTechModel([]);
        $cruiser = ObjectService::getUnitObjectByMachineName('cruiser');

        // Weapon tech gives 50%, ion tech another 5% → +55% of base: 400 + 220 = 620.
        $this->playerService->setResearchLevel('weapon_technology', 5, false);
        $this->playerService->setResearchLevel('ion_technology', 5, false);
        $this->assertEquals(620, $cruiser->properties->attack->calculate($this->playerService)->totalValue);
    }

    public function testIonTechnologyDoesNotAffectOtherUnits(): void
    {
        $this->createAndSetUserTechModel([]);
        $lightLaser = ObjectService::getUnitObjectByMachineName('light_laser');
        $battleShip = ObjectService::getUnitObjectByMachineName('battle_ship');

        // Ion technology must not change other units' attack.
        $this->playerService->setResearchLevel('weapon_technology', 0, false);
        $this->playerService->setResearchLevel('ion_technology', 10, false);

        $this->assertEquals(100, $lightLaser->properties->attack->calculate($this->playerService)->totalValue);
        $this->assertEquals(1000, $battleShip->properties->attack->calculate($this->playerService)->totalValue);

        // Weapon technology bonus still applies to them as normal.
        $this->playerService->setResearchLevel('weapon_technology', 2, false);
        $this->assertEquals(120, $lightLaser->properties->attack->calculate($this->playerService)->totalValue);
    }

    public function testBomberAttackScalesWithPlasmaTechnology(): void
    {
        $this->createAndSetUserTechModel([]);
        $bomber = ObjectService::getUnitObjectByMachineName('bomber');

        $this->playerService->setResearchLevel('weapon_technology', 0, false);

        // Base attack is 1000 at plasma technology level 0.
        $this->playerService->setResearchLevel('plasma_technology', 0, false);
        $this->assertEquals(1000, $bomber->properties->attack->calculate($this->playerService)->totalValue);

        // Level 5: 1000 + intdiv(1000 * 5, 100) = 1050.
        $this->playerService->setResearchLevel('plasma_technology', 5, false);
        $this->assertEquals(1050, $bomber->properties->attack->calculate($this->playerService)->totalValue);

        // Level 10: 1000 + 100 = 1100.
        $this->playerService->setResearchLevel('plasma_technology', 10, false);
        $this->assertEquals(1100, $bomber->properties->attack->calculate($this->playerService)->totalValue);
    }

    public function testPlasmaTurretAttackScalesWithPlasmaTechnology(): void
    {
        $this->createAndSetUserTechModel([]);
        $plasmaTurret = ObjectService::getUnitObjectByMachineName('plasma_turret');

        $this->playerService->setResearchLevel('weapon_technology', 0, false);

        // Base attack is 3000 at plasma technology level 0.
        $this->playerService->setResearchLevel('plasma_technology', 0, false);
        $this->assertEquals(3000, $plasmaTurret->properties->attack->calculate($this->playerService)->totalValue);

        // Level 6: 3000 + intdiv(3000 * 6, 100) = 3180.
        $this->playerService->setResearchLevel('plasma_technology', 6, false);
        $this->assertEquals(3180, $plasmaTurret->properties->attack->calculate($this->playerService)->totalValue);

        // Level 10: 3000 + 300 = 3300.
        $this->playerService->setResearchLevel('plasma_technology', 10, false);
        $this->assertEquals(3300, $plasmaTurret->properties->attack->calculate($this->playerService)->totalValue);
    }

    public function testPlasmaTechnologyStacksWithWeaponTechnologyOnBombers(): void
    {
        $this->createAndSetUserTechModel([]);
        $bomber = ObjectService::getUnitObjectByMachineName('bomber');

        // Weapon tech gives 50%, plasma tech another 5% → +55% of base: 1000 + 550 = 1550.
        $this->playerService->setResearchLevel('weapon_technology', 5, false);
        $this->playerService->setResearchLevel('plasma_technology', 5, false);
        $this->assertEquals(1550, $bomber->properties->attack->calculate($this->playerService)->totalValue);
    }

    public function testPlasmaTechnologyDoesNotAffectOtherUnits(): void
    {
        $this->createAndSetUserTechModel([]);
        $cruiser = ObjectService::getUnitObjectByMachineName('cruiser');
        $heavyLaser = ObjectService::getUnitObjectByMachineName('heavy_laser');

        // Plasma technology must not change other units' attack.
        $this->playerService->setResearchLevel('weapon_technology', 0, false);
        $this->playerService->setResearchLevel('plasma_technology', 10, false);

        $this->assertEquals(400, $cruiser->properties->attack->calculate($this->playerService)->totalValue);
        $this->assertEquals(250, $heavyLaser->properties->attack->calculate($this->playerService)->totalValue);

        // Weapon technology bonus still applies to them as normal.
        $this->playerService->setResearchLevel('weapon_technology', 2, false);
        $this->assertEquals(480, $cruiser->properties->attack->calculate($this->playerService)->totalValue);
    }
}
