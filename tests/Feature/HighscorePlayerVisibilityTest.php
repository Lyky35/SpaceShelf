<?php

namespace Tests\Feature;

use OGame\Models\Highscore;
use OGame\Models\User;
use OGame\Services\HighscoreService;
use OGame\Services\InitialUserDataService;
use Tests\IsolatedAccountTestCase;

/**
 * Human leaderboard opt-out (users.hide_from_highscore), mirroring the
 * admin bot toggle: flagged players must disappear from the highscore
 * list without touching their rank rows or anything else.
 */
class HighscorePlayerVisibilityTest extends IsolatedAccountTestCase
{
    /**
     * Create a full fixture player (planet + tech) with a ranked
     * highscore row, optionally flagged invisible.
     */
    private function createRankedPlayer(bool $hidden): User
    {
        $user = User::factory()->create();
        resolve(InitialUserDataService::class)->createFor($user);

        Highscore::updateOrCreate(['player_id' => $user->id], [
            'general' => 5000,
            'economy' => 5000,
            'military' => 5000,
            'research' => 5000,
            'general_rank' => 97,
            'economy_rank' => 97,
            'military_rank' => 97,
            'research_rank' => 97,
        ]);

        if ($hidden) {
            // Users guard all attributes (no $fillable); set via forceFill.
            $user->forceFill(['hide_from_highscore' => true])->save();
        }

        return $user;
    }

    /**
     * @return array<int, array<string,mixed>>
     */
    private function highscoreList(): array
    {
        $service = resolve(HighscoreService::class);
        $service->setHighscoreType(0);

        return $service->getHighscorePlayers(500, 1);
    }

    private function inList(array $list, int $userId): bool
    {
        foreach ($list as $row) {
            if ((int) $row['id'] === $userId) {
                return true;
            }
        }

        return false;
    }

    public function testVisiblePlayerIsListed(): void
    {
        $visible = $this->createRankedPlayer(false);

        $this->assertTrue($this->inList($this->highscoreList(), $visible->id));
    }

    public function testHiddenPlayerIsExcludedAndOthersRemain(): void
    {
        $hidden = $this->createRankedPlayer(true);
        $visible = $this->createRankedPlayer(false);

        $list = $this->highscoreList();

        $this->assertFalse($this->inList($list, $hidden->id), 'Opted-out player must not appear');
        $this->assertTrue($this->inList($list, $visible->id), 'Other players must be unaffected');
    }

    public function testUnhidingTakesEffectImmediately(): void
    {
        $player = $this->createRankedPlayer(true);
        $this->assertFalse($this->inList($this->highscoreList(), $player->id));

        $player->forceFill(['hide_from_highscore' => false])->save();

        // The hidden-user count is part of the cache key, so the list
        // recomputes without waiting for the 5 minute TTL.
        $this->assertTrue($this->inList($this->highscoreList(), $player->id));
    }
}
