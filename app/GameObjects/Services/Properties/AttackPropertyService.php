<?php

namespace OGame\GameObjects\Services\Properties;

use OGame\GameObjects\Services\Properties\Abstracts\ObjectPropertyService;
use OGame\Services\PlayerService;

/**
 * Class AttackPropertyService.
 *
 * @package OGame\Services
 */
class AttackPropertyService extends ObjectPropertyService
{
    protected string $propertyName = 'attack';

    /**
     * Defense units whose attack power additionally scales with laser technology level.
     *
     * @var string[]
     */
    private const LASER_TECH_BONUS_UNITS = ['light_laser', 'heavy_laser'];

    /**
     * Units whose attack power additionally scales with ion technology level.
     *
     * @var string[]
     */
    private const ION_TECH_BONUS_UNITS = ['cruiser', 'ion_cannon'];

    /**
     * Units whose attack power additionally scales with plasma technology level.
     *
     * @var string[]
     */
    private const PLASMA_TECH_BONUS_UNITS = ['bomber', 'plasma_turret'];

    /**
     * @inheritdoc
     */
    protected function getBonusPercentage(PlayerService $player): int
    {
        $weapons_technology_level = $player->getEffectiveCombatLevel('weapon_technology');
        // Every level technology gives 10% bonus.
        $bonus_percentage = $weapons_technology_level * 10;

        // SpaceShelf balance tweak: laser towers additionally benefit from laser
        // technology research, gaining 10% of their base attack per research level.
        if (in_array($this->parent_object->machine_name, self::LASER_TECH_BONUS_UNITS, true)) {
            $bonus_percentage += $player->getResearchLevel('laser_technology') * 10;
        }

        // SpaceShelf balance tweak: cruisers and ion cannons additionally
        // benefit from ion technology research, gaining 1% of their base
        // attack per research level.
        if (in_array($this->parent_object->machine_name, self::ION_TECH_BONUS_UNITS, true)) {
            $bonus_percentage += $player->getResearchLevel('ion_technology');
        }

        // SpaceShelf balance tweak: bombers and plasma turrets additionally
        // benefit from plasma technology research, gaining 1% of their base
        // attack per research level.
        if (in_array($this->parent_object->machine_name, self::PLASMA_TECH_BONUS_UNITS, true)) {
            $bonus_percentage += $player->getResearchLevel('plasma_technology');
        }

        return $bonus_percentage;
    }
}
