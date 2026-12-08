<?php

namespace OGame\Services;

use OGame\Factories\PlanetServiceFactory;
use OGame\Models\Planet;
use OGame\Models\Resources;
use OGame\Services\Auction\AuctionCatalog;

class MerchantPaymentSources
{
    public function balances(PlayerService $player, array $previewIds): array
    {
        return Planet::where('user_id', $player->getId())->where('destroyed', 0)->whereIn('planet_type', [1, 3])
            ->orderBy('id')->get()->map(function ($planet) use ($player, $previewIds) {
                $source = ['id' => (int) $planet->id, 'type' => (int) $planet->planet_type,
                    'label' => $planet->name." [{$planet->galaxy}:{$planet->system}:{$planet->planet}] ".
                        __($planet->planet_type == 3 ? 't_ingame.fleet.moon' : 't_ingame.fleet.planet')];
                if (in_array((int) $planet->id, $previewIds, true)) {
                    app()->makeWith(PlanetService::class, ['planet' => $planet, 'player' => $player])->updateResources(false);
                }
                foreach (AuctionCatalog::RESOURCES as $key) {
                    $source[$key] = sprintf('%.0f', max(0, floor($planet->$key)));
                }
                return $source;
            })->all();
    }

    /** 调用方已锁定账号，并按天体 ID 升序传入来源。 */
    public function deduct(PlayerService $player, array $sources): void
    {
        foreach ($sources as $pid => $row) {
            $model = Planet::whereKey($pid)->where('user_id', $player->getId())->where('destroyed', 0)
                ->whereIn('planet_type', [1, 3])->lockForUpdate()->first();
            abort_unless($model !== null, 403, __('auction.source_invalid'));
            $body = app(PlanetServiceFactory::class)->makeFromModel($model, $player);
            $body->update();
            foreach ($row as $key => $amount) {
                $balance = $body->{$key}()->get();
                abort_if(
                    $amount && ($balance < $amount || ($balance >= 9007199254740992 && $balance - ($balance - $amount) != $amount)),
                    422,
                    __('auction.shortage', ['source' => $model->name, 'resource' => __('t_merchant.'.$key)])
                );
            }
            abort_unless($body->deductResourcesAtomic(new Resources($row['metal'], $row['crystal'], $row['deuterium'])), 422, __('auction.source_invalid'));
        }
    }
}
