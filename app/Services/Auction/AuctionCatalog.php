<?php

namespace OGame\Services\Auction;

use DomainException;

final class AuctionCatalog
{
    public const BASE = ['bronze' => 5000, 'silver' => 30000, 'gold' => 200000];
    public const RESOURCES = ['metal', 'crystal', 'deuterium'];
    private const BOOSTERS = [
        'metal' => ['de922af379061263a56d7204d1c395cefcfb7d75', 'ba85cc2b8a5d986bbfba6954e2164ef71af95d4a', '05294270032e5dc968672425ab5611998c409166'],
        'crystal' => ['3c9f85221807b8d593fa5276cdf7af9913c4a35d', '422db99aac4ec594d483d8ef7faadc5d40d6f7d3', '118d34e685b5d1472267696d1010a393a59aed03'],
        'deuterium' => ['d9fa5f359e80ff4f4c97545d07c66dbadab1d1be', 'e4b78acddfa6fd0234bcb814b676271898b0dbb3', '5560a1580a0330e8aadf05cb5bfe6bc3200406e2'],
    ];

    public static function items(int $version = 1): array
    {
        if ($version !== 1) {
            throw new DomainException('Unknown item version');
        }
        $result = [];
        foreach (AuctionRobots::items() as $robot) {
            $tier = $robot['tier_key'];
            $result[$robot['ref']] = [
                'type' => $robot['name_key'], 'tier' => $tier,
                'value' => ['bronze' => 1800, 'silver' => 7200, 'gold' => 21600][$tier],
                'image' => '/img/icons/'.$robot['image_hash'].'-100x.png',
            ];
        }
        foreach (self::BOOSTERS as $type => $refs) {
            $building = $type === 'deuterium' ? 'deuterium_synthesizer' : $type.'_mine';
            foreach ($refs as $index => $ref) {
                $result[$ref] = [
                    'type' => $type, 'tier' => array_keys(self::BASE)[$index],
                    'value' => ($index + 1) * 10, 'image' => "/img/objects/buildings/{$building}_small.jpg",
                ];
            }
        }
        return $result;
    }

    public static function display(string $key, int $version): array
    {
        $item = self::items($version)[$key];
        $resource = in_array($item['type'], self::RESOURCES, true);
        $name = $resource
            ? __('auction.booster', ['resource' => __('t_merchant.'.$item['type'])])
            : __('t_resources.'.$item['type'].'.title');
        return $item + [
            'key' => $key, 'version' => $version,
            'name' => __('t_ingame.shop.tier_'.$item['tier']).' '.$name,
            'effect' => $resource ? __('auction.growth', ['value' => $item['value']])
                : __('auction.reduction', ['minutes' => $item['value'] / 60]),
        ];
    }
}
