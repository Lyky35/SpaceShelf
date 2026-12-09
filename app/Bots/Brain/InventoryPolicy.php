<?php

namespace OGame\Bots\Brain;

use Illuminate\Support\Str;
use OGame\Bots\Personality;
use OGame\Services\Auction\AuctionCatalog;
use OGame\Services\Auction\AuctionInventory;
use OGame\Services\PlanetService;
use OGame\Services\PlayerService;
use Throwable;

/**
 * Inventory policy (fork-original, best-effort — NOT a documented
 * upstream mechanic).
 *
 * Auction winnings would otherwise pile up unused in the inventory, so the
 * bot spends what it won the way an active player would:
 *
 * - Resource boosters go on the planet whose mine for that resource produces
 *   the most — the absolute gain scales with it — which is also the only kind
 *   of body the auction house accepts. A second booster of the same resource
 *   simply extends the running effect; one of a different resource waits.
 * - Queue robots (kraken, detroid, newtron) are only spent when the matching
 *   queue is at least as long as the robot's reduction, so a 6-hour robot is
 *   never burned on a 30-minute job; the biggest robot that fits goes first.
 *   A robot with no matching queue — nothing being built, researched or
 *   produced there — simply waits in the inventory until there is work.
 *
 * Like the other policies this one carries no bot-specific persistence — the
 * inventory, the queues and the item effects are all read from the game's own
 * tables — and every spend goes through AuctionInventory::consume(), the same
 * path a human's "use item" button takes, token and idempotency included.
 */
final class InventoryPolicy
{
    public function __construct(
        private AuctionInventory $inventory,
    ) {
    }

    /**
     * Run one pass of the inventory policy: spend every held item that has a
     * worthwhile use right now. Returns the number of items used.
     */
    public function conduct(BrainSnapshot $snapshot, Personality $personality): int
    {
        if (!config('bots.inventory.enabled', true)) {
            return 0;
        }

        $player = $snapshot->player;
        if ($player->isInVacationMode()) {
            return 0;
        }

        // Biggest items first: the longest queues are the ones worth the
        // biggest reductions, and whatever is left still fits shorter ones.
        $holdings = $this->inventory->holdings($player->getId());
        usort($holdings, fn (array $a, array $b) => $b['value'] <=> $a['value']);

        $used = 0;
        foreach ($holdings as $item) {
            $used += $this->useItem($player, $snapshot, $item);
        }

        return $used;
    }

    /**
     * Spend one held item if the game says it is usable right now.
     *
     * @param array<string, mixed> $item One row of AuctionInventory::holdings().
     */
    private function useItem(PlayerService $player, BrainSnapshot $snapshot, array $item): int
    {
        $uid = $player->getId();
        $key = (string) $item['key'];
        $version = (int) $item['version'];
        $type = (string) $item['type'];
        $value = (int) $item['value'];

        if (in_array($type, AuctionCatalog::RESOURCES, true)) {
            // Resource boosters: the planet whose mine for this resource
            // produces the most. There is no partial-use case — the effect
            // always runs its full seven days once it starts.
            $planet = $this->bestPlanetFor($snapshot, $type);
            if ($planet === null) {
                return 0;
            }

            return $this->spend($player, $uid, $key, $version, $planet->getPlanetId());
        }

        // Queue robots: kraken and detroid shorten one planet's queue, while
        // newtron shortens the research queue wherever it runs (pid 0). The
        // first candidate whose queue fully fits the robot takes it.
        $candidates = $type === 'newtron'
            ? [0]
            : array_map(fn (PlanetService $planet) => $planet->getPlanetId(), $snapshot->planets);

        foreach ($candidates as $pid) {
            $preview = $this->previewOrSkip($uid, $key, $version, $pid);
            if ($preview === null) {
                continue;
            }

            // Only spend a robot when the queue is at least as long as its
            // reduction; burning it on a shorter queue throws the rest away.
            if (($preview['seconds'] ?? 0) < $value) {
                continue;
            }

            return $this->spend($player, $uid, $key, $version, $pid);
        }

        return 0;
    }

    /**
     * Preview-then-consume one item through the engine's own use path. The
     * token pins the target state: consume() re-checks it under a lock, so a
     * target that changed in between is rejected and the bot simply skips.
     */
    private function spend(PlayerService $player, int $uid, string $key, int $version, int $pid): int
    {
        try {
            $preview = $this->inventory->preview($uid, $key, $version, $pid);
            if (!($preview['usable'] ?? false)) {
                return 0;
            }

            $this->inventory->consume($player, [
                'planet_id' => $pid,
                'item_key' => $key,
                'item_version' => $version,
                'token' => (string) $preview['token'],
                'request_id' => (string) Str::uuid(),
            ]);

            return 1;
        } catch (Throwable) {
            // Target changed, item gone, engine says no: skip silently, the
            // way a human whose screen went stale just retries later.
            return 0;
        }
    }

    /**
     * @return array<string, mixed>|null The preview, or null when the engine
     *                                   rejects this target outright.
     */
    private function previewOrSkip(int $uid, string $key, int $version, int $pid): array|null
    {
        try {
            return $this->inventory->preview($uid, $key, $version, $pid);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The owned planet whose production of the given resource is the highest
     * — a booster's absolute gain scales with the mine it lifts. Snapshot
     * planets only: the auction house rejects moons for boosters anyway.
     */
    private function bestPlanetFor(BrainSnapshot $snapshot, string $resource): PlanetService|null
    {
        $best = null;
        $bestRate = -1.0;

        foreach ($snapshot->planets as $planet) {
            $rate = match ($resource) {
                'metal' => $planet->getMetalProductionPerSecond(),
                'crystal' => $planet->getCrystalProductionPerSecond(),
                'deuterium' => $planet->getDeuteriumProductionPerSecond(),
                default => 0.0,
            };

            if ($rate > $bestRate) {
                $bestRate = $rate;
                $best = $planet;
            }
        }

        return $best;
    }
}
