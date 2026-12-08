<?php

namespace OGame\Services\ImportExport;

use OGame\Services\Auction\AuctionCatalog;
use stdClass;

final class OfferRules
{
    public const PRICE = ['bronze' => 5000, 'silver' => 30000, 'gold' => 200000];
    public const FEE = ['bronze' => 500, 'silver' => 1500, 'gold' => 4500];
    public const MAX_REROLLS = 2;

    public static function tier(int $roll): string
    {
        return $roll <= 70 ? 'bronze' : ($roll <= 95 ? 'silver' : 'gold');
    }

    public static function candidates(string $tier, int $version, string|null $previous): array
    {
        $items = AuctionCatalog::items($version);
        $isBooster = fn (array $item) => in_array($item['type'], AuctionCatalog::RESOURCES, true);
        return array_keys(array_filter($items, fn ($item, $key) =>
            $item['tier'] === $tier && $key !== $previous &&
            ($previous === null || $isBooster($item) === $isBooster($items[$previous])), ARRAY_FILTER_USE_BOTH));
    }

    public static function draw(stdClass $offer): string
    {
        $pool = self::candidates($offer->tier, $offer->item_version, $offer->current_item_key);
        return $pool[random_int(0, count($pool) - 1)];
    }

    public static function payment(int $price, array $sources, int $honor): int
    {
        $target = $price * 2;
        abort_if($honor < 0 || $honor > (int) ceil($price / 100), 422, __('import_export.amount'));
        $half = 200 * $honor;
        $smallest = $honor ? 200 : PHP_INT_MAX;
        foreach ($sources as $row) {
            foreach (['metal' => 2, 'crystal' => 3, 'deuterium' => 6] as $key => $weight) {
                $amount = $row[$key];
                abort_if($amount < 0 || $amount > $price, 422, __('import_export.amount'));
                if ($amount > 0) {
                    $half += $amount * $weight;
                    $smallest = min($smallest, $weight);
                }
            }
        }
        abort_if($half < $target || $half - $target >= $smallest, 422, __('import_export.amount'));
        return $half;
    }
}
