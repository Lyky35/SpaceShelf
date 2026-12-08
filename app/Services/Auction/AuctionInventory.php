<?php

namespace OGame\Services\Auction;

use Illuminate\Support\Facades\DB;
use OGame\Factories\PlanetServiceFactory;
use OGame\Models\Planet;
use OGame\Models\User;
use OGame\Services\PlayerService;
use OGame\Services\QueueTimeReductionService;

class AuctionInventory
{
    public function holdings(int $uid): array
    {
        return DB::table('player_items')->where('user_id', $uid)->where('quantity', '>', 0)
            ->get()->map(fn ($row) => AuctionCatalog::display($row->item_key, $row->item_version) + ['quantity' => (int) $row->quantity])
            ->sortBy(fn ($item) => [$item['type'], $item['value']])->values()->all();
    }

    public function preview(int $uid, string $key, int $version, int $pid, bool $lock = false): array
    {
        abort_unless($version === 1 && isset(AuctionCatalog::items()[$key]), 422, __('auction.invalid'));
        $item = AuctionCatalog::display($key, $version);
        $type = $item['type'];
        $now = now()->timestamp;
        if ($type !== 'newtron') {
            $target = Planet::whereKey($pid)->where('user_id', $uid)->where('destroyed', 0);
            if ($lock) {
                $target->lockForUpdate();
            }
            $body = $target->first();
            abort_unless($body !== null, 403, __('auction.source_invalid'));
        } else {
            abort_if($pid !== 0, 422, __('auction.invalid'));
        }
        if (in_array($type, AuctionCatalog::RESOURCES, true)) {
            abort_if($body->planet_type != 1, 422, __('auction.source_invalid'));
            $active = DB::table('planet_item_effects')->where(['planet_id' => $pid, 'resource_type' => $type])
                ->where('ends_at', '>', $now)->first();
            $usable = !$active || ($active->item_key === $key && (int) $active->item_version === $version);
            return ['token' => (string) ($active->ends_at ?? 0), 'usable' => $usable, 'current_end' => $active->ends_at ?? null,
                'ends_at' => ($active->ends_at ?? $now) + 604800];
        }
        $table = ['kraken' => 'building_queues', 'newtron' => 'research_queues', 'detroid' => 'unit_queues'][$type];
        $query = DB::table($table)->where('processed', 0)->where('time_end', '>', $now);
        if ($type === 'newtron') {
            $query->whereIn('planet_id', DB::table('planets')->select('id')->where('user_id', $uid));
        } else {
            $query->where('planet_id', $pid);
        }
        if ($type !== 'detroid') {
            $query->where('building', 1)->where('canceled', 0);
        }
        if ($lock) {
            $query->lockForUpdate();
        }
        $orders = $query->orderBy('time_start')->orderBy('id')->get(['id', 'time_start', 'time_end']);
        $duration = $orders->sum(fn ($o) => max(0, $o->time_end - max($now, $o->time_start)));
        return ['token' => (string) ($orders->first()->id ?? 0), 'usable' => $duration > 0,
            'seconds' => min($duration, $item['value'])];
    }

    public function consume(PlayerService $player, array $data): array
    {
        $uid = $player->getId();
        $pid = (int) ($data['planet_id'] ?? 0);
        $key = $data['item_key'];
        $version = (int) $data['item_version'];
        $hash = hash('sha256', json_encode([$pid, $key, $version, $data['token']], JSON_THROW_ON_ERROR));
        return DB::transaction(function () use ($uid, $pid, $key, $version, $player, $hash, $data) {
            $user = User::whereKey($uid)->lockForUpdate()->firstOrFail();
            $prior = DB::table('item_movements')->where(['user_id' => $uid, 'request_id' => $data['request_id']])->lockForUpdate()->first();
            if ($prior) {
                abort_unless(hash_equals($prior->payload_hash, $hash), 409, __('auction.changed'));
                return json_decode($prior->result, true, flags: JSON_THROW_ON_ERROR);
            }
            abort_if($user->vacation_mode, 403, __('auction.vacation'));
            $preview = $this->preview($uid, $key, $version, $pid, true);
            abort_if(!$preview['usable'] || $preview['token'] !== $data['token'], 409, __('auction.target_changed'));
            $holding = ['user_id' => $uid, 'item_key' => $key, 'item_version' => $version];
            $stock = DB::table('player_items')->where($holding)->lockForUpdate()->first();
            abort_unless($stock && $stock->quantity > 0, 409, __('auction.empty'));
            $item = AuctionCatalog::items($version)[$key];
            $planet = $pid ? app(PlanetServiceFactory::class)->makeForPlayer($player, $pid, false) : null;
            if (isset($preview['seconds'])) {
                $queues = app(QueueTimeReductionService::class);
                if ($item['type'] === 'newtron') {
                    $seconds = $queues->reduceResearchTime($player, $item['value']);
                } else {
                    abort_if($planet === null, 409, __('auction.target_changed'));
                    $seconds = $item['type'] === 'kraken'
                        ? $queues->reduceBuildingTime($planet, $item['value'])
                        : $queues->reduceUnitTime($planet, $item['value']);
                }
                abort_if(!$seconds, 409, __('auction.target_changed'));
                $result = ['seconds' => $seconds];
            } else {
                abort_if($planet === null, 409, __('auction.target_changed'));
                $planet->update();
                $lookup = ['planet_id' => $pid, 'resource_type' => $item['type']];
                $active = DB::table('planet_item_effects')->where($lookup)->first();
                $start = $active && $active->ends_at > now()->timestamp ? $active->starts_at : now()->timestamp;
                DB::table('planet_item_effects')->updateOrInsert($lookup, ['item_key' => $key, 'item_version' => $version,
                    'bonus_percent' => $item['value'], 'starts_at' => $start, 'ends_at' => $preview['ends_at']]);
                DB::table('planets')->where('id', $pid)->update(['has_item_effects' => true]);
                $planet->reloadPlanet();
                $planet->updateResourceProductionStats();
                $result = ['ends_at' => $preview['ends_at']];
            }
            DB::table('player_items')->where($holding)->decrement('quantity');
            $result['quantity'] = $stock->quantity - 1;
            DB::table('item_movements')->insert($holding + ['kind' => 'use', 'quantity_delta' => -1,
                'request_id' => $data['request_id'], 'payload_hash' => $hash, 'target_planet_id' => $pid ?: null,
                'result' => json_encode($result, JSON_THROW_ON_ERROR)]);
            return $result;
        }, 3);
    }
}
