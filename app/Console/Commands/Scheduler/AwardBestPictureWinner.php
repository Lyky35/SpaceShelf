<?php

namespace OGame\Console\Commands\Scheduler;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use OGame\Factories\PlayerServiceFactory;
use OGame\GameMessages\ExpeditionGainItem;
use OGame\Services\Auction\AuctionCatalog;
use OGame\Services\ChatService;
use OGame\Services\MessageService;

/**
 * Daily "Best Picture Of The Universe" draw (fork-original, best-effort):
 * expedition super-nova photos (ExpeditionFailed variation 9) record contest
 * entries; this command consumes one undrawn entry per run, grants the
 * winner a random shop-catalog item (the auction's 70/25/5 tier split,
 * logged as a 'contest' movement) and announces the win in the public chat.
 */
#[Description('Draw one daily Best Picture Of The Universe winner from expedition super-nova photo entries and grant the prize item')]
#[Signature('spaceshelf:scheduler:award-best-picture-winner')]
class AwardBestPictureWinner extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(PlayerServiceFactory $playerServiceFactory): int
    {
        // Pick one undrawn photo entry at random. The entry is consumed even
        // if the grant below were to fail midway, so exactly one winner is
        // drawn per run and no entry can ever pay out twice.
        $entry = DB::table('expedition_best_picture_entries')
            ->whereNull('drawn_at')
            ->orderByRaw('RAND()')
            ->first();

        if ($entry === null) {
            return 0;
        }

        DB::table('expedition_best_picture_entries')
            ->where('id', $entry->id)
            ->update(['drawn_at' => now()]);

        $player = $playerServiceFactory->make((int)$entry->user_id, true);
        $messageService = resolve(MessageService::class, ['player' => $player]);

        // Same tier split the expedition item finds and auction rounds use
        // (70% bronze / 25% silver / 5% gold).
        $roll = random_int(1, 100);
        $tier = $roll <= 70 ? 'bronze' : ($roll <= 95 ? 'silver' : 'gold');
        $pool = array_keys(array_filter(
            AuctionCatalog::items(),
            static fn (array $item): bool => $item['tier'] === $tier,
        ));
        $itemKey = $pool[random_int(0, count($pool) - 1)];
        $itemName = (string)AuctionCatalog::display($itemKey, 1)['name'];

        // Grant the prize with the 'contest' movement kind — the CHECK
        // constraint ties every ledger kind to its grant source.
        $holding = ['user_id' => $player->getId(), 'item_key' => $itemKey, 'item_version' => 1];
        DB::table('item_movements')->insert($holding + ['kind' => 'contest', 'quantity_delta' => 1]);
        DB::table('player_items')->insertOrIgnore($holding + ['quantity' => 0]);
        DB::table('player_items')->where($holding)->increment('quantity');

        // Prize message (variation 4 = Best Picture contest prize) plus the
        // public chat announcement.
        $messageService->sendSystemMessageToPlayer($player, ExpeditionGainItem::class, [
            'message_variation_id' => 4,
            'item' => $itemName,
        ]);
        resolve(ChatService::class)->announceBestPictureWinner($player->getUsername(), $itemName);

        $this->info("{$player->getUsername()} won the Best Picture Of The Universe draw (prize: {$itemName}).");

        return 0;
    }
}
