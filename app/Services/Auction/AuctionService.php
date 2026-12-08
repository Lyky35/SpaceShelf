<?php

namespace OGame\Services\Auction;

use Illuminate\Support\Facades\DB;
use OGame\Models\Message;
use OGame\Models\User;
use OGame\Services\MerchantPaymentSources;
use OGame\Services\PlayerService;
use stdClass;

class AuctionService
{
    private const TIMEZONE = 'Etc/GMT-8'; // IANA uses the opposite sign for fixed UTC offsets.

    public function tick(): void
    {
        $expired = DB::table('auction_rounds')->where('status', 'open')->where('ends_at', '<=', now()->timestamp)
            ->orderBy('id')->pluck('id');
        foreach ($expired as $id) {
            $this->settle($id);
        }
        $clock = now(self::TIMEZONE);
        $start = $clock->copy()->startOfHour();
        if ($clock->timestamp >= (int) $start->timestamp + 2100) {
            return;
        }
        $slot = ['slot_date' => $start->toDateString(), 'slot_hour' => $start->hour];
        if (DB::table('auction_rounds')->where($slot)->exists()) {
            return;
        }
        $roll = random_int(1, 100);
        $tier = $roll <= 70 ? 'bronze' : ($roll <= 95 ? 'silver' : 'gold');
        $pool = array_keys(array_filter(AuctionCatalog::items(), fn ($item) => $item['tier'] === $tier));
        $base = AuctionCatalog::BASE[$tier];
        DB::table('auction_rounds')->insertOrIgnore($slot + [
            'starts_at' => (int) $start->timestamp, 'ends_at' => (int) $start->timestamp + random_int(2100, 2700),
            'item_key' => $pool[random_int(0, count($pool) - 1)], 'tier' => $tier,
            'opening_points' => random_int(intdiv($base * 8, 10), intdiv($base * 12, 10)),
        ]);
    }

    private function settle(int $id): void
    {
        DB::transaction(function () use ($id) {
            $round = DB::table('auction_rounds')->where('id', $id)->lockForUpdate()->first();
            if ($round === null || $round->status !== 'open' || $round->ends_at > now()->timestamp) {
                return;
            }
            $winner = DB::table('auction_bids')->where(['round_id' => $id, 'seq' => $round->bid_count])->value('user_id');
            $user = $winner ? User::whereKey($winner)->lockForUpdate()->first() : null;
            $status = $round->bid_count ? 'winner_deleted' : 'unsold';
            if ($user) {
                $item = ['user_id' => $user->id, 'item_key' => $round->item_key, 'item_version' => $round->item_version];
                DB::table('item_movements')->insert($item + ['kind' => 'award', 'quantity_delta' => 1, 'round_id' => $id]);
                DB::table('player_items')->insertOrIgnore($item + ['quantity' => 0]);
                DB::table('player_items')->where($item)->increment('quantity');
                $this->notify($user->id, 'won', $round);
                $status = 'sold';
            }
            DB::table('auction_rounds')->where('id', $id)->update(['status' => $status, 'settled_at' => now()->timestamp]);
        }, 3);
    }

    private function notify(int $user, string $event, stdClass $round): void
    {
        $message = new Message();
        $message->user_id = $user;
        $message->key = 'auction_notice';
        $message->params = ['event' => $event, 'item' => $round->item_key, 'version' => $round->item_version];
        $message->save();
    }

    public function state(PlayerService $player, int $historyLimit = 3, array $sourceIds = []): array
    {
        $clock = now(self::TIMEZONE);
        $next = $clock->copy()->startOfHour()->addHour();
        $round = DB::table('auction_rounds')->where('slot_date', $clock->toDateString())
            ->where('slot_hour', $clock->hour)->first();
        if (!$round && $clock->minute < 35) {
            $next = $clock->copy()->startOfHour();
        }
        $state = ['round' => null, 'phase' => 'waiting', 'now' => $clock->timestamp, 'next' => $next->timestamp,
            'timezone' => self::TIMEZONE, 'timezone_label' => 'GMT'.$clock->format('P'), 'vacation' => $player->isInVacationMode()];
        if ($round) {
            $mine = DB::table('auction_bids')->where(['round_id' => $round->id, 'user_id' => $player->getId()])
                ->where('seq', '<=', $round->bid_count)->orderByDesc('seq')->value('personal_total_after') ?? 0;
            $leader = $this->leader($round);
            $state['phase'] = $round->status === 'open' && $clock->timestamp >= $round->ends_at ? 'settling' : $round->status;
            $elapsedBuckets = intdiv(max(0, $clock->timestamp - $round->starts_at), 300);
            $state['round'] = [
                'id' => $round->id, 'seq' => $round->bid_count, 'item' => AuctionCatalog::display($round->item_key, $round->item_version),
                'opening' => (string) $round->opening_points, 'highest' => (string) $round->highest_points,
                'minimum' => (string) ($round->bid_count ? $round->highest_points + $round->min_increment : $round->opening_points),
                'mine' => (string) $mine, 'leader' => $leader?->username, 'leading' => $leader && (int) $leader->id === $player->getId(),
                'owned' => (int) DB::table('player_items')->where(['user_id' => $player->getId(), 'item_key' => $round->item_key, 'item_version' => $round->item_version])->value('quantity'),
                'minutes' => max(5, ((int) ceil(($round->ends_at - $round->starts_at) / 300) - $elapsedBuckets) * 5),
            ];
        }
        $state['history'] = DB::table('auction_rounds')->where('status', '!=', 'open')->latest('starts_at')
            ->limit($historyLimit)->get()->map(fn ($r) => [
                'at' => $r->ends_at, 'name' => AuctionCatalog::display($r->item_key, $r->item_version)['name'],
                'status' => $r->status, 'price' => (string) $r->highest_points, 'winner' => $this->leader($r)?->username,
            ]);
        $state['sources'] = app(MerchantPaymentSources::class)->balances($player, $sourceIds ?: [$player->getCurrentPlanetId()]);
        return $state;
    }

    private function leader(stdClass $round): stdClass|null
    {
        return $round->bid_count ? DB::table('auction_bids as b')->join('users as u', 'u.id', '=', 'b.user_id')
            ->where(['b.round_id' => $round->id, 'b.seq' => $round->bid_count])->first(['u.id', 'u.username']) : null;
    }

    public function receipt(int $user, string $request): array|null
    {
        $bid = DB::table('auction_bids')->where(['user_id' => $user, 'request_id' => $request])->first();
        if (!$bid) {
            return null;
        }
        $sources = DB::table('auction_bid_sources')->where('bid_id', $bid->id)->orderBy('source_planet_id')->get()
            ->map(fn ($s) => ['planet_id' => $s->source_planet_id, 'metal' => (string) $s->metal,
                'crystal' => (string) $s->crystal, 'deuterium' => (string) $s->deuterium]);
        return ['round_id' => $bid->round_id, 'seq' => $bid->seq, 'delta' => (string) $bid->delta_points,
            'total' => (string) $bid->personal_total_after, 'sources' => $sources];
    }

    public function bid(PlayerService $player, int $id, array $data): array|null
    {
        $sources = [];
        $weighted = 0;
        foreach ($data['sources'] as $row) {
            $pid = (int) $row['planet_id'];
            abort_if(isset($sources[$pid]), 422, __('auction.invalid'));
            foreach (['metal' => 2, 'crystal' => 3, 'deuterium' => 6] as $key => $factor) {
                $amount = (int) $row[$key];
                abort_if($amount < 0 || $amount > 9007199254740991 || $amount > intdiv(PHP_INT_MAX - $weighted, $factor), 422, __('auction.invalid'));
                $weighted += $amount * $factor;
                $sources[$pid][$key] = $amount;
            }
            abort_if(!array_filter($sources[$pid]), 422, __('auction.invalid'));
        }
        ksort($sources, SORT_NUMERIC);
        $seq = (int) $data['expected_seq'];
        $hash = hash('sha256', json_encode([$id, $seq, $sources], JSON_THROW_ON_ERROR));
        $request = $data['request_id'];
        $points = intdiv($weighted, 2);
        $uid = $player->getId();
        return DB::transaction(function () use ($player, $uid, $id, $request, $hash, $points, $sources, $seq) {
            $round = DB::table('auction_rounds')->where('id', $id)->lockForUpdate()->first();
            abort_unless($round !== null, 404);
            $user = User::whereKey($uid)->lockForUpdate()->firstOrFail();
            $prior = DB::table('auction_bids')->where(['user_id' => $uid, 'request_id' => $request])->lockForUpdate()->first();
            if ($prior) {
                abort_unless(hash_equals($prior->payload_hash, $hash), 409, __('auction.changed'));
                return $this->receipt($uid, $request);
            }
            abort_if($user->vacation_mode, 403, __('auction.vacation'));
            abort_if($round->status !== 'open' || now()->timestamp >= $round->ends_at || $round->bid_count != $seq, 409, __('auction.changed'));
            $mine = (int) DB::table('auction_bids')->where(['round_id' => $id, 'user_id' => $uid])->orderByDesc('seq')->value('personal_total_after');
            abort_if($points > PHP_INT_MAX - $mine - $round->min_increment, 422, __('auction.invalid'));
            $total = $points + $mine;
            abort_if($total < ($seq ? $round->highest_points + $round->min_increment : $round->opening_points), 422, __('auction.too_low'));
            $former = $this->leader($round);
            app(MerchantPaymentSources::class)->deduct($player, $sources);
            abort_if(now()->timestamp >= $round->ends_at, 409, __('auction.changed'));
            $bid = DB::table('auction_bids')->insertGetId(['round_id' => $id, 'seq' => $seq + 1, 'user_id' => $uid,
                'request_id' => $request, 'payload_hash' => $hash, 'delta_points' => $points, 'personal_total_after' => $total, 'accepted_at' => now()->timestamp]);
            foreach ($sources as $pid => $row) {
                DB::table('auction_bid_sources')->insert($row + ['bid_id' => $bid, 'source_planet_id' => $pid]);
            }
            DB::table('auction_rounds')->where('id', $id)->update(['highest_points' => $total, 'bid_count' => $seq + 1]);
            if ($former && $former->id != $uid && User::whereKey($former->id)->where('auctioneer_notifications', true)->where('commander_expires_at', '>', now())->exists()) {
                $this->notify($former->id, 'outbid', $round);
            }
            return $this->receipt($uid, $request);
        }, 3);
    }
}
