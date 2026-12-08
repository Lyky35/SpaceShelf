<?php

namespace OGame\Services\ImportExport;

use Illuminate\Support\Facades\DB;
use OGame\Enums\DarkMatterTransactionType;
use OGame\Models\User;
use OGame\Services\Auction\AuctionCatalog;
use OGame\Services\DarkMatterService;
use OGame\Services\MerchantPaymentSources;
use OGame\Services\PlayerService;
use stdClass;

class ImportExportService
{
    private const TZ = 'Etc/GMT-8';

    public function __construct(private MerchantPaymentSources $sources, private DarkMatterService $darkMatter)
    {
    }

    public function state(PlayerService $player, array $sourceIds = []): array
    {
        $clock = now(self::TZ);
        $uid = $player->getId();
        $user = User::findOrFail($uid);
        $offers = DB::table('import_export_offers')->where('user_id', $uid);
        $offer = (clone $offers)->where('offer_date', $clock->toDateString())->first();
        $previous = (clone $offers)->where('offer_date', '<', $clock->toDateString())
            ->where('status', 'claimed')->latest('offer_date')->first();
        $isOpen = $offer?->status === 'opened';
        $state = ['now' => $clock->timestamp, 'next' => $clock->copy()->addDay()->startOfDay()->timestamp,
            'day' => $clock->toDateString(), 'phase' => $offer === null ? 'needs_offer' : $offer->status,
            'honor' => (string) $user->honor, 'dm' => (string) $user->dark_matter, 'vacation' => (bool) $user->vacation_mode,
            'sources' => $this->sources->balances($player, $sourceIds ?: [$player->getCurrentPlanetId()]),
            'previous' => $previous ? ['day' => $previous->offer_date, 'name' => AuctionCatalog::display($previous->current_item_key, $previous->item_version)['name']] : null,
            'buy' => $offer?->status === 'offered' && !$user->vacation_mode, 'claim' => $isOpen,
            'reroll' => $isOpen && !$user->vacation_mode && $offer->rerolls_used < OfferRules::MAX_REROLLS && $user->dark_matter >= $offer->reroll_dm];
        if ($offer) {
            $state['offer'] = ['id' => $offer->id, 'revision' => (int) $offer->revision,
                'tier' => $offer->tier, 'quality' => __('t_ingame.shop.tier_'.$offer->tier),
                'price' => (string) $offer->price_points, 'fee' => (string) $offer->reroll_dm,
                'remaining' => OfferRules::MAX_REROLLS - $offer->rerolls_used];
            if ($offer->current_item_key !== null) {
                $state['offer']['item'] = AuctionCatalog::display($offer->current_item_key, $offer->item_version);
                $state['offer']['owned'] = (int) DB::table('player_items')->where(['user_id' => $uid,
                    'item_key' => $offer->current_item_key, 'item_version' => $offer->item_version])->value('quantity');
            }
        }
        return $state;
    }

    public function today(int $uid): void
    {
        DB::transaction(function () use ($uid) {
            User::whereKey($uid)->lockForUpdate()->firstOrFail();
            $clock = now(self::TZ);
            $offers = DB::table('import_export_offers')->where('user_id', $uid);
            $expired = (clone $offers)->where('status', 'opened')->where('expires_at', '<=', $clock->timestamp)
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($expired as $old) {
                $this->claim($old, 'auto_claim', null, null);
            }
            if (!(clone $offers)->where('offer_date', $clock->toDateString())->exists()) {
                $tier = OfferRules::tier(random_int(1, 100));
                DB::table('import_export_offers')->insert(['user_id' => $uid, 'offer_date' => $clock->toDateString(),
                    'tier' => $tier, 'price_points' => OfferRules::PRICE[$tier], 'reroll_dm' => OfferRules::FEE[$tier],
                    'expires_at' => $clock->copy()->addDay()->startOfDay()->timestamp]);
            }
        }, 3);
    }

    public function settleExpired(): void
    {
        DB::table('import_export_offers')->whereNotNull('user_id')->where('status', 'opened')
            ->where('expires_at', '<=', now()->timestamp)->chunkById(100, function ($rows) {
                foreach ($rows as $row) {
                    DB::transaction(function () use ($row) {
                        if (!User::whereKey($row->user_id)->lockForUpdate()->first()) {
                            return;
                        }
                        $offer = DB::table('import_export_offers')->where('id', $row->id)->lockForUpdate()->first();
                        if ($offer !== null && $offer->status === 'opened' && $offer->expires_at <= now()->timestamp) {
                            $this->claim($offer, 'auto_claim', null, null);
                        }
                    }, 3);
                }
            });
    }

    public function receipt(int $uid, string $request): array|null
    {
        $result = DB::table('import_export_actions')->where(['user_id' => $uid, 'request_id' => $request])->value('result');
        return $result === null ? null : json_decode($result, true, flags: JSON_THROW_ON_ERROR);
    }

    public function execute(PlayerService $player, int $id, string $action, array $data): array
    {
        $sources = [];
        foreach ($data['sources'] ?? [] as $source) {
            $pid = (int) $source['planet_id'];
            abort_if(isset($sources[$pid]), 422, __('auction.invalid'));
            foreach (AuctionCatalog::RESOURCES as $key) {
                $sources[$pid][$key] = (int) $source[$key];
            }
            abort_unless(array_filter($sources[$pid]) !== [], 422, __('auction.invalid'));
        }
        ksort($sources, SORT_NUMERIC);
        $revision = (int) $data['expected_revision'];
        $honor = (int) ($data['honor'] ?? 0);
        $request = $data['request_id'];
        $hash = hash('sha256', json_encode([$id, $action, $revision, $sources, $honor], JSON_THROW_ON_ERROR));
        return DB::transaction(function () use ($player, $id, $action, $sources, $honor, $request, $revision, $hash) {
            $user = User::whereKey($player->getId())->lockForUpdate()->firstOrFail();
            $offer = DB::table('import_export_offers')->where(['id' => $id, 'user_id' => $user->id])->lockForUpdate()->first();
            abort_unless($offer !== null, 404);
            $prior = DB::table('import_export_actions')->where(['user_id' => $user->id, 'request_id' => $request])->lockForUpdate()->first();
            if ($prior) {
                abort_unless(hash_equals($prior->payload_hash, $hash), 409, __('import_export.changed'));
                return json_decode($prior->result, true, flags: JSON_THROW_ON_ERROR);
            }
            if ($action === 'claim' && $offer->status === 'claimed' && $offer->expires_at <= now()->timestamp) {
                $last = DB::table('import_export_actions')->where(['offer_id' => $id, 'revision_after' => $offer->revision])->value('result');
                return json_decode($last, true, flags: JSON_THROW_ON_ERROR);
            }
            abort_unless((int) $offer->revision === $revision, 409, __('import_export.changed'));
            if ($action === 'claim') {
                abort_unless($offer->status === 'opened', 409, __('import_export.changed'));
                return $this->claim($offer, $action, $request, $hash);
            }
            abort_if($user->vacation_mode, 403, __('auction.vacation'));
            abort_if($offer->expires_at <= now()->timestamp, 409, __('import_export.changed'));
            if ($action === 'buy') {
                abort_unless($offer->status === 'offered', 409, __('import_export.changed'));
                $half = OfferRules::payment($offer->price_points, $sources, $honor);
                abort_if($honor > max(0, $user->honor), 422, __('import_export.low_honor'));
                $this->sources->deduct($player, $sources);
                if ($honor) {
                    DB::table('users')->where('id', $user->id)->decrement('honor', $honor);
                }
                $charges = ['honor_spent' => $honor, 'paid_half_points' => $half];
                $changes = ['status' => 'opened', 'opened_at' => now()->timestamp];
            } else {
                abort_unless($action === 'reroll' && $offer->status === 'opened' && $offer->rerolls_used < OfferRules::MAX_REROLLS, 409, __('import_export.changed'));
                abort_if($user->dark_matter < $offer->reroll_dm, 422, __('import_export.low_dm'));
                $tx = $this->darkMatter->debit(
                    $user,
                    $offer->reroll_dm,
                    DarkMatterTransactionType::IMPORT_EXPORT_REROLL->value,
                    __('import_export.reroll').' #'.$id
                );
                $charges = ['dm_transaction_id' => $tx, 'dm_spent' => $offer->reroll_dm];
                $changes = ['rerolls_used' => $offer->rerolls_used + 1];
            }
            $changes['current_item_key'] = OfferRules::draw($offer);
            abort_if(now()->timestamp >= $offer->expires_at, 409, __('import_export.changed'));
            return $this->record($offer, $action, $request, $hash, $changes, $charges, $sources);
        }, 3);
    }

    private function claim(stdClass $offer, string $action, string|null $request, string|null $hash): array
    {
        $holding = ['user_id' => $offer->user_id, 'item_key' => $offer->current_item_key, 'item_version' => $offer->item_version];
        DB::table('item_movements')->insert($holding + ['kind' => 'import', 'quantity_delta' => 1, 'import_offer_id' => $offer->id]);
        DB::table('player_items')->insertOrIgnore($holding + ['quantity' => 0]);
        DB::table('player_items')->where($holding)->increment('quantity');
        return $this->record($offer, $action, $request, $hash, ['status' => 'claimed', 'claimed_at' => now()->timestamp]);
    }

    private function record(stdClass $offer, string $action, string|null $request, string|null $hash, array $changes, array $charges = [], array $sources = []): array
    {
        $changes['revision'] = $offer->revision + 1;
        $item = $changes['current_item_key'] ?? $offer->current_item_key;
        $result = ['offer_id' => $offer->id, 'action' => $action, 'revision' => $changes['revision'],
            'item_key' => $item, 'item_version' => $offer->item_version, 'sources' => $sources,
            'honor' => (string) ($charges['honor_spent'] ?? 0), 'half_points' => (string) ($charges['paid_half_points'] ?? 0),
            'dm' => (string) ($charges['dm_spent'] ?? 0)];
        foreach ($result['sources'] as &$amounts) {
            $amounts = array_map('strval', $amounts);
        }
        unset($amounts);
        $actionId = DB::table('import_export_actions')->insertGetId($charges + ['offer_id' => $offer->id,
            'user_id' => $offer->user_id, 'action' => $action, 'request_id' => $request, 'payload_hash' => $hash,
            'revision_after' => $changes['revision'], 'item_before' => $offer->current_item_key, 'item_after' => $item,
            'result' => json_encode($result, JSON_THROW_ON_ERROR)]);
        foreach ($sources as $pid => $amounts) {
            DB::table('import_export_payment_sources')->insert($amounts + ['action_id' => $actionId, 'source_planet_id' => $pid]);
        }
        DB::table('import_export_offers')->where('id', $offer->id)->update($changes);
        return $result;
    }
}
