<?php

namespace OGame\Bots\Brain;

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OGame\Bots\Personality;
use OGame\Services\Auction\AuctionService;
use stdClass;
use Throwable;

/**
 * Auction house policy (fork-original, best-effort — NOT a documented
 * upstream mechanic).
 *
 * The universe runs one auctioneer round per hour. Bots do not camp every
 * sale: each account makes a single interest decision per item — stable for
 * that bot+round, so the same account either wants the item or it does not,
 * for the whole round — and only `participation_chance` of the population
 * comes back with money. When a bot does want an item it always bids the
 * smallest amount that would take the lead (the opening price, or the
 * standing high plus one increment when it was outbid), it never puts more
 * than `resource_cap` of its combined stockpile into the bid, and it buys at
 * most `max_bids_per_day` times per calendar day, so even a hot streak never
 * turns into an addiction.
 *
 * Payment is spread over the bot's planets and moons and priced with the
 * auction's own metal/crystal/deuterium weightings; the allocation is
 * solved to land on exactly the required points so the bid is never a
 * cent more than the minimum. Like the other policies this one carries no
 * bot-specific persistence — the round, the standing bids and the wallets
 * are all read from the game's own tables.
 */
final class AuctionPolicy
{
    /**
     * Auction price weights, mirroring AuctionService::bid().
     */
    private const WEIGHTS = ['metal' => 2, 'crystal' => 3, 'deuterium' => 6];

    public function __construct(
        private AuctionService $auction,
    ) {
    }

    /**
     * Run one pass of the auction policy: consider the currently open round
     * and, when the bot wants the item and can stay inside its budget, place
     * the minimum leading bid. Returns the number of bids placed.
     */
    public function conduct(BrainSnapshot $snapshot, Personality $personality): int
    {
        if (!config('bots.auctioneer.enabled', true)) {
            return 0;
        }

        $round = $this->openRound();
        if ($round === null) {
            return 0;
        }

        $player = $snapshot->player;
        if ($player->isInVacationMode()) {
            return 0;
        }

        $uid = $player->getId();
        $roundId = (int) $round->id;

        // The bot's own standing total this round and who currently leads.
        $mine = (int) DB::table('auction_bids')
            ->where(['round_id' => $roundId, 'user_id' => $uid])
            ->orderByDesc('seq')
            ->value('personal_total_after');
        $leaderId = $round->bid_count
            ? DB::table('auction_bids')->where(['round_id' => $roundId, 'seq' => $round->bid_count])->value('user_id')
            : null;

        // Already the highest bidder: nothing to defend, and outbidding
        // yourself would only burn resources.
        if ($leaderId !== null && (int) $leaderId === $uid) {
            return 0;
        }

        if (!$this->wants($uid, $roundId)) {
            return 0;
        }

        // Daily cap: a bot that already bought something today sits out the
        // rest of the day's rounds, however tempting the next item is.
        if (!$this->mayBidToday($uid)) {
            return 0;
        }

        // The smallest cumulative total that would take the lead.
        $required = $round->bid_count
            ? (int) $round->highest_points + (int) $round->min_increment
            : (int) $round->opening_points;
        $delta = $required - $mine;
        if ($delta <= 0) {
            return 0;
        }

        $bodies = $this->bodies($snapshot);

        // Budget: never spend more than `resource_cap` of the combined
        // stockpile, priced the auction's way. The bid needs at least
        // 2*delta weighted units to buy delta points.
        $availableWeighted = 0;
        foreach ($bodies as $body) {
            foreach (self::WEIGHTS as $key => $factor) {
                $availableWeighted += $body[$key] * $factor;
            }
        }
        $cap = (float) config('bots.auctioneer.resource_cap', 0.25);
        $budgetWeighted = (int) floor($availableWeighted * $cap);
        if (2 * $delta > $budgetWeighted) {
            return 0;
        }

        $payment = $this->paymentFor($delta, $bodies);
        if ($payment === null) {
            return 0;
        }

        $weighted = 0;
        foreach ($payment as $row) {
            foreach (self::WEIGHTS as $key => $factor) {
                $weighted += $row[$key] * $factor;
            }
        }
        if ($weighted > $budgetWeighted) {
            return 0;
        }

        try {
            $this->auction->bid($player, $roundId, [
                'request_id' => (string) Str::uuid(),
                'expected_seq' => (int) $round->bid_count,
                'sources' => $payment,
            ]);

            return 1;
        } catch (Throwable) {
            // Outbid mid-flight, round closed, wallet moved: the engine's
            // own guards reject the bid and the transaction rolls back. The
            // bot simply misses this one and may try again next visit.
            return 0;
        }
    }

    /**
     * The round open right now (universe-wide), or null when the auction
     * house between rounds.
     */
    private function openRound(): stdClass|null
    {
        $now = now()->timestamp;

        $round = DB::table('auction_rounds')
            ->where('status', 'open')
            ->where('starts_at', '<=', $now)
            ->where('ends_at', '>', $now)
            ->orderBy('id')
            ->first();

        return $round instanceof stdClass ? $round : null;
    }

    /**
     * One stable interest decision per (bot, item). Deriving it from the ids
     * keeps it identical across heartbeats without any bot-side storage, so
     * roughly `participation_chance` of the accounts chase each round.
     */
    private function wants(int $uid, int $roundId): bool
    {
        $chance = (float) config('bots.auctioneer.participation_chance', 0.10);
        if ($chance <= 0.0) {
            return false;
        }
        if ($chance >= 1.0) {
            return true;
        }

        $bucket = crc32($uid . ':' . $roundId) % 10000;

        return $bucket < (int) round($chance * 10000);
    }

    /**
     * Whether the account still has bid budget left for today. Counts the
     * bids accepted since the start of the current calendar day, so a busy
     * auction evening still costs a bot at most `max_bids_per_day` purchases.
     */
    private function mayBidToday(int $uid): bool
    {
        $max = (int) config('bots.auctioneer.max_bids_per_day', 1);
        if ($max <= 0) {
            return false;
        }

        $dayStart = (int) Date::now()->startOfDay()->timestamp;

        return DB::table('auction_bids')
            ->where('user_id', $uid)
            ->where('accepted_at', '>=', $dayStart)
            ->count() < $max;
    }

    /**
     * Every payable body (planets and moons) with its floored, non-negative
     * balances — the same view MerchantPaymentSources::balances() shows a
     * human at the bidding screen.
     *
     * @return array<int, array{planet_id: int, metal: int, crystal: int, deuterium: int}>
     */
    private function bodies(BrainSnapshot $snapshot): array
    {
        $bodies = [];
        foreach (array_merge($snapshot->planets, $snapshot->moons) as $planet) {
            $resources = $planet->getResources();
            $bodies[] = [
                'planet_id' => $planet->getPlanetId(),
                'metal' => (int) max(0, floor($resources->metal->get())),
                'crystal' => (int) max(0, floor($resources->crystal->get())),
                'deuterium' => (int) max(0, floor($resources->deuterium->get())),
            ];
        }

        return $bodies;
    }

    /**
     * Solve a payment of exactly `$points` auction points out of the given
     * bodies, or null when the stockpiles cannot produce that exact amount.
     *
     * Points are half weighted units, and crystal is worth 1.5 points, so an
     * exact bid only exists for particular metal/crystal/deuterium mixes.
     * The solver prefers metal (the only whole-point coin), then deuterium,
     * then crystal in pairs, and returns the spread rows for AuctionService.
     *
     * @param array<int, array{planet_id: int, metal: int, crystal: int, deuterium: int}> $bodies
     * @return array<int, array{planet_id: int, metal: int, crystal: int, deuterium: int}>|null
     */
    private function paymentFor(int $points, array $bodies): array|null
    {
        $metal = $crystal = $deuterium = 0;
        foreach ($bodies as $body) {
            $metal += $body['metal'];
            $crystal += $body['crystal'];
            $deuterium += $body['deuterium'];
        }

        // Even target: weighted = 2*points, crystal used in whole pairs.
        $even = $this->solve($points, $metal, $deuterium, $crystal, false);
        if ($even !== null) {
            return $this->spread($bodies, $even[0], $even[1], $even[2]);
        }

        // Odd target: one spare crystal rounds the price up onto `points`.
        if ($points >= 1) {
            $odd = $this->solve($points - 1, $metal, $deuterium, $crystal, true);
            if ($odd !== null) {
                return $this->spread($bodies, $odd[0], $odd[1] + 1, $odd[2]);
            }
        }

        return null;
    }

    /**
     * Find metal/crystal/deuterium amounts buying exactly `$target` whole
     * points (weighted 2*$target) plus, when `$oddCrystal`, one extra
     * crystal that tips the weighted sum onto 2*$target+1 (still `$target`
     * points after the auction's halving). Returns [metal, crystal,
     * deuterium] or null when the caps make it unreachable.
     *
     * @return array{0: int, 1: int, 2: int}|null
     */
    private function solve(int $target, int $metal, int $deuterium, int $crystal, bool $oddCrystal): array|null
    {
        if ($target < 0 || ($oddCrystal && $crystal < 1)) {
            return null;
        }

        // Crystal only lands on whole points in pairs (or one spare when the
        // odd branch is allowed), so the "3-point chunks" available are
        // deuterium plus half-pairs of crystal.
        $chunkCap = $deuterium + ($oddCrystal ? intdiv($crystal - 1, 2) : intdiv($crystal, 2));
        $chunksMin = intdiv(max(0, $target - $metal) + 2, 3);
        $chunksMax = min(intdiv($target, 3), $chunkCap);
        if ($chunksMin > $chunksMax) {
            return null;
        }

        $chunks = $chunksMin;
        $usedMetal = $target - 3 * $chunks;
        $usedDeuterium = min($chunks, $deuterium);
        $pairs = $chunks - $usedDeuterium;
        $usedCrystal = $oddCrystal ? 2 * $pairs + 1 : 2 * $pairs;

        return [$usedMetal, $usedCrystal, $usedDeuterium];
    }

    /**
     * Spread the chosen resource totals over the bodies, richest-first, into
     * the source rows AuctionService::bid() expects.
     *
     * @param array<int, array{planet_id: int, metal: int, crystal: int, deuterium: int}> $bodies
     * @return array<int, array{planet_id: int, metal: int, crystal: int, deuterium: int}>
     */
    private function spread(array $bodies, int $metal, int $crystal, int $deuterium): array
    {
        $rows = [];
        $restMetal = $metal;
        $restCrystal = $crystal;
        $restDeuterium = $deuterium;

        foreach ($bodies as $body) {
            if ($restMetal <= 0 && $restCrystal <= 0 && $restDeuterium <= 0) {
                break;
            }

            $takeMetal = min($restMetal, $body['metal']);
            $takeCrystal = min($restCrystal, $body['crystal']);
            $takeDeuterium = min($restDeuterium, $body['deuterium']);

            if ($takeMetal > 0 || $takeCrystal > 0 || $takeDeuterium > 0) {
                $rows[] = [
                    'planet_id' => $body['planet_id'],
                    'metal' => $takeMetal,
                    'crystal' => $takeCrystal,
                    'deuterium' => $takeDeuterium,
                ];
            }

            $restMetal -= $takeMetal;
            $restCrystal -= $takeCrystal;
            $restDeuterium -= $takeDeuterium;
        }

        return $rows;
    }
}
