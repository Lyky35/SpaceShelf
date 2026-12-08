<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use OGame\Models\Highscore;
use OGame\Models\User;
use OGame\Services\HighscoreService;
use OGame\Services\InitialUserDataService;
use Tests\IsolatedAccountTestCase;

/**
 * SpaceShelf tests for the military sub-highscores (vanilla types 4-7:
 * lost/built/destroyed/honor). Two regressions pinned here:
 *
 * 1. UserTechObserver used to assign placeholder ranks only for the four
 *    main types, leaving a new player's subtype ranks NULL. MySQL sorts NULLs
 *    first in ASC order, so unranked players floated to the TOP of the
 *    subtype lists with empty rank cells — visible for up to 24h since the
 *    rank pipeline became a daily midnight snapshot.
 * 2. HighscoreService now defensively sorts NULL-rank rows to the bottom, so
 *    a row that somehow lacks a subtype rank can never flood the first page.
 */
class HighscoreMilitarySublistsTest extends IsolatedAccountTestCase
{
    /**
     * @var array<int, string>
     */
    private const SUBTYPE_RANK_COLUMNS = [
        'military_lost_rank',
        'military_built_rank',
        'military_destroyed_rank',
        'honor_rank',
    ];

    /**
     * A player created through InitialUserDataService (UserTech created ->
     * observer fires) must get placeholder ranks for ALL highscore types.
     */
    public function testNewPlayersGetPlaceholderRanksForAllSubtypes(): void
    {
        $user = User::factory()->create(['time' => (string) Date::now()->timestamp]);
        resolve(InitialUserDataService::class)->createFor($user);

        $highscore = Highscore::where('player_id', $user->id)->firstOrFail();

        foreach (self::SUBTYPE_RANK_COLUMNS as $column) {
            $this->assertNotNull($highscore->{$column}, "{$column} stayed NULL for a new player.");
            $this->assertGreaterThan(0, (int) $highscore->{$column});
        }
    }

    /**
     * Even when a subtype rank is NULL (legacy row, scheduler gap), the
     * player list must put it after every ranked row instead of at the top.
     */
    public function testUnrankedPlayersSortLastInSubtypeLists(): void
    {
        $player = User::factory()->create(['time' => (string) Date::now()->timestamp]);
        resolve(InitialUserDataService::class)->createFor($player);

        // Simulate the pre-fix state: subtype rank never assigned.
        Highscore::where('player_id', $player->id)->update(['military_built_rank' => null]);

        Cache::flush();

        $service = resolve(HighscoreService::class);
        $service->setHighscoreType(5); // military_built
        $rows = $service->getHighscorePlayers(5000, 1);

        $playerIndex = null;
        $lastRankedIndex = -1;
        foreach ($rows as $index => $row) {
            if ($row['id'] === $player->id) {
                $playerIndex = $index;
            }
            if ($row['rank'] !== null) {
                $lastRankedIndex = $index;
            }
        }

        $this->assertNotNull($playerIndex, 'Unranked player missing from the subtype list.');
        $this->assertGreaterThan(
            $lastRankedIndex,
            $playerIndex,
            'NULL-rank player was not sorted after every ranked player.'
        );
    }
}
