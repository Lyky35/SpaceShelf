<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use OGame\Models\Highscore;
use OGame\Models\User;
use OGame\Services\HighscoreService;
use OGame\Services\InitialUserDataService;
use Tests\IsolatedAccountTestCase;

/**
 * Highscore movement indicator (SpaceShelf fork-original, best-effort, NOT
 * documented upstream): GenerateHighscoreRanks snapshots each rank into a
 * prev_*_rank column before overwriting it, and HighscoreService exposes the
 * delta as `movement` (positive = climbed) which players_points.blade.php
 * renders as the up/down arrow next to the position.
 */
class HighscoreMovementTest extends IsolatedAccountTestCase
{
    /**
     * Create a full fixture player (planet + tech) with a highscore row at a
     * known score, starting from a clean rank state (NULL ranks, no movement
     * baseline — i.e. the state right after the prev-rank migration).
     */
    private function createRankedPlayer(int $general): User
    {
        $user = User::factory()->create(['time' => (string) Date::now()->timestamp]);
        resolve(InitialUserDataService::class)->createFor($user);

        Highscore::updateOrCreate(['player_id' => $user->id], [
            'general' => $general,
            'economy' => $general,
            'military' => $general,
            'research' => $general,
        ]);

        // Strip any observer-assigned ranks so the first scheduler run
        // starts from NULL and leaves no movement baseline behind.
        Highscore::where('player_id', $user->id)->update([
            'general_rank' => null,
            'economy_rank' => null,
            'research_rank' => null,
            'military_rank' => null,
            'prev_general_rank' => null,
            'prev_economy_rank' => null,
            'prev_research_rank' => null,
            'prev_military_rank' => null,
        ]);

        return $user;
    }

    /**
     * Isolate the fixture players: drop every other highscore row (current
     * test user, seeded accounts) so ranks are exactly 1..2. Runs inside the
     * test transaction and rolls back with it.
     *
     * @param array<int, int> $keepUserIds
     */
    private function keepOnlyPlayers(array $keepUserIds): void
    {
        Highscore::whereNotIn('player_id', $keepUserIds)->delete();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function highscoreList(): array
    {
        $service = resolve(HighscoreService::class);
        $service->setHighscoreType(0);

        return $service->getHighscorePlayers(500, 1);
    }

    public function testFirstRankRunAssignsRanksWithoutMovementBaseline(): void
    {
        $top = $this->createRankedPlayer(5000);
        $low = $this->createRankedPlayer(3000);
        $this->keepOnlyPlayers([$top->id, $low->id]);

        Artisan::call('spaceshelf:scheduler:generate-highscore-ranks');

        $topRow = Highscore::where('player_id', $top->id)->firstOrFail();
        $lowRow = Highscore::where('player_id', $low->id)->firstOrFail();

        $this->assertSame(1, $topRow->general_rank);
        $this->assertSame(2, $lowRow->general_rank);
        // First run has nothing to compare against: prev stays NULL, so the
        // list renders an empty movement cell instead of a fake delta.
        $this->assertNull($topRow->prev_general_rank);
        $this->assertNull($lowRow->prev_general_rank);
    }

    public function testMovementReflectsRankChangeSinceLastUpdate(): void
    {
        $climber = $this->createRankedPlayer(3000);
        $leader = $this->createRankedPlayer(5000);
        $this->keepOnlyPlayers([$climber->id, $leader->id]);

        // First update: leader on top.
        Artisan::call('spaceshelf:scheduler:generate-highscore-ranks');

        // Second update: scores swap, so the order flips.
        Highscore::where('player_id', $climber->id)->update(['general' => 9000]);
        Highscore::where('player_id', $leader->id)->update(['general' => 1000]);
        Artisan::call('spaceshelf:scheduler:generate-highscore-ranks');

        $climberRow = Highscore::where('player_id', $climber->id)->firstOrFail();
        $leaderRow = Highscore::where('player_id', $leader->id)->firstOrFail();

        $this->assertSame(1, $climberRow->general_rank);
        $this->assertSame(2, $leaderRow->general_rank);
        // Baseline is the rank from the first run.
        $this->assertSame(2, $climberRow->prev_general_rank);
        $this->assertSame(1, $leaderRow->prev_general_rank);

        // The leaderboard rows expose the delta: +1 climbed, -1 dropped.
        Cache::flush();
        $rows = collect($this->highscoreList());

        $this->assertSame(1, $rows->firstWhere('id', $climber->id)['movement'] ?? null);
        $this->assertSame(-1, $rows->firstWhere('id', $leader->id)['movement'] ?? null);
    }

    public function testMovementIsNullWithoutABaseline(): void
    {
        $player = $this->createRankedPlayer(5000);
        $this->keepOnlyPlayers([$player->id]);

        Artisan::call('spaceshelf:scheduler:generate-highscore-ranks');

        Cache::flush();
        $rows = collect($this->highscoreList());

        $this->assertNotNull($rows->firstWhere('id', $player->id));
        $this->assertNull($rows->firstWhere('id', $player->id)['movement'] ?? null);
    }

    public function testRankCommandBustsTheLiveListCache(): void
    {
        $first = $this->createRankedPlayer(5000);
        $second = $this->createRankedPlayer(3000);
        $this->keepOnlyPlayers([$first->id, $second->id]);

        Artisan::call('spaceshelf:scheduler:generate-highscore-ranks');

        // Warm the 5-minute list cache.
        $before = collect($this->highscoreList());
        $this->assertSame(1, $before->firstWhere('id', $first->id)['rank'] ?? null);

        // Swap scores and re-rank WITHOUT flushing the cache manually — the
        // scheduler must bust the live key (which embeds the opt-out counts)
        // so fresh ranks and movement show up immediately.
        Highscore::where('player_id', $first->id)->update(['general' => 1000]);
        Highscore::where('player_id', $second->id)->update(['general' => 9000]);
        Artisan::call('spaceshelf:scheduler:generate-highscore-ranks');

        $after = collect($this->highscoreList());
        $this->assertSame(1, $after->firstWhere('id', $second->id)['rank'] ?? null);
        $this->assertSame(2, $after->firstWhere('id', $first->id)['rank'] ?? null);
        $this->assertSame(1, $after->firstWhere('id', $second->id)['movement'] ?? null);
        $this->assertSame(-1, $after->firstWhere('id', $first->id)['movement'] ?? null);
    }
}
