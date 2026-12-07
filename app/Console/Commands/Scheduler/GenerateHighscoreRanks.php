<?php

namespace OGame\Console\Commands\Scheduler;

use Cache;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use OGame\Enums\HighscoreTypeEnum;
use OGame\Models\AllianceHighscore;
use OGame\Models\Bot;
use OGame\Models\Highscore;
use OGame\Models\User;
use OGame\Services\SettingsService;

#[Description('Generates Highscore rank data for players and alliances')]
#[Signature('spaceshelf:scheduler:generate-highscore-ranks')]
class GenerateHighscoreRanks extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(SettingsService $settingsService): void
    {
        $adminVisible = $settingsService->highscoreAdminVisible();

        foreach (HighscoreTypeEnum::cases() as $type) {
            $this->updatePlayerRank($type, $adminVisible);
            $this->updateAllianceRank($type);
        }

        // Clear highscore cache so changes are reflected immediately
        $this->clearHighscoreCache();
        $this->info("\nHighscore cache cleared.");
    }

    /**
     * Clear all highscore-related cache entries.
     */
    private function clearHighscoreCache(): void
    {
        // Clear player count cache for both admin visible states
        Cache::forget('highscore-player-count-0');
        Cache::forget('highscore-player-count-1');

        // Clear alliance count cache
        Cache::forget('highscore-alliance-count');

        // SpaceShelf: the player list cache key embeds the per-bot and
        // per-user leaderboard opt-out counts (HighscoreService::
        // getHighscorePlayers), so recompute them here and bust exactly the
        // live keys — otherwise fresh ranks and movement indicators stay
        // stale until the 5 minute TTL lapses.
        $hiddenBotCount = Bot::where('hide_from_highscore', true)->count();
        $hiddenUserCount = User::where('hide_from_highscore', true)->count();

        // Clear highscore list cache for all types and pages
        foreach (HighscoreTypeEnum::cases() as $type) {
            for ($page = 1; $page <= 100; $page++) {
                foreach (['0', '1'] as $adminVisible) {
                    Cache::forget(sprintf('highscores-%s-%d-%s-%d-%d', $type->name, $page, $adminVisible, $hiddenBotCount, $hiddenUserCount));
                }
                Cache::forget(sprintf('alliance-highscores-%s-%d', $type->name, $page));
            }
        }
    }

    private function updatePlayerRank(HighscoreTypeEnum $type, bool $adminVisible): void
    {
        $rank = 1;
        $this->info("\nUpdating player highscore ranks for $type->name...");

        // Set Legor's rank to 0 (Legor is excluded from highscore, ranked players start at 1)
        $legor = User::where('username', 'Legor')->first();
        if ($legor) {
            $legorHighscore = Highscore::where('player_id', $legor->id)->first();
            if ($legorHighscore) {
                $legorHighscore->{$type->name.'_rank'} = 0;
                // SpaceShelf: zero the movement baseline too, so a later
                // re-listing starts fresh instead of showing a stale delta.
                $legorHighscore->{'prev_'.$type->name.'_rank'} = 0;
                $legorHighscore->save();
            }
        }

        // Set admin users' ranks to 0 if admins are excluded from highscore
        if (!$adminVisible) {
            $adminUsers = User::whereHas('roles', function ($query) {
                $query->where('name', 'admin');
            })->get();

            foreach ($adminUsers as $adminUser) {
                $adminHighscore = Highscore::where('player_id', $adminUser->id)->first();
                if ($adminHighscore) {
                    $adminHighscore->{$type->name.'_rank'} = 0;
                    // SpaceShelf: zero the movement baseline too (see above).
                    $adminHighscore->{'prev_'.$type->name.'_rank'} = 0;
                    $adminHighscore->save();
                }
            }
        }

        // Order by the highscore value in descending order, and by the player creation date in ascending order.
        // This ensures that:
        // - The highest ranked players are at the top of the list.
        // - If two players have the same highscore value, the player who joined the game first will be ranked higher.
        // Legor is excluded from highscore ranking entirely.
        // Admin users are excluded if the highscore_admin_visible setting is disabled.
        $query = Highscore::query()
            ->join('users', 'highscores.player_id', '=', 'users.id')
            ->where('users.username', '!=', 'Legor')
            ->select('highscores.*')
            ->orderByDesc($type->name)
            ->oldest('users.created_at');

        // Exclude admin users from ranking if setting is disabled
        if (!$adminVisible) {
            $query->whereNotExists(function ($subQuery) {
                $subQuery->selectRaw('1')
                    ->from('model_has_roles')
                    ->join('roles', 'model_has_roles.role_id', '=', 'roles.id')
                    ->whereColumn('model_has_roles.model_id', 'users.id')
                    ->where('model_has_roles.model_type', User::class)
                    ->where('roles.name', 'admin');
            });
        }

        $bar = $this->output->createProgressBar();
        $bar->start($query->count());

        $query->chunk(200, function ($highscores) use ($type, &$bar, &$rank) {
            /** @var Collection<int, Highscore> $highscores */
            foreach ($highscores as $highscore) {
                // SpaceShelf: snapshot the rank from the previous run before
                // overwriting it — the highscore list renders the delta
                // (HighscoreService `movement`) as its up/down indicator.
                $highscore->{'prev_'.$type->name.'_rank'} = $highscore->{$type->name.'_rank'};
                $highscore->{$type->name.'_rank'} = $rank;
                $highscore->save();
                $bar->advance();
                $rank++;
            }
        });
        $this->info("\nAll player highscores for type $type->name completed!\n");
    }

    private function updateAllianceRank(HighscoreTypeEnum $type): void
    {
        $rank = 1;
        $this->info("\nUpdating alliance highscore ranks for $type->name...");

        // Order by the highscore value in descending order, and by the alliance creation date in ascending order.
        // This ensures that:
        // - The highest ranked alliances are at the top of the list.
        // - If two alliances have the same highscore value, the alliance that was created first will be ranked higher.
        $query = AllianceHighscore::query()
            ->join('alliances', 'alliance_highscores.alliance_id', '=', 'alliances.id')
            ->select('alliance_highscores.*')
            ->orderByDesc($type->name)
            ->oldest('alliances.created_at');

        $bar = $this->output->createProgressBar();
        $bar->start($query->count());

        $query->chunk(200, function ($highscores) use ($type, &$bar, &$rank) {
            /** @var Collection<int, AllianceHighscore> $highscores */
            foreach ($highscores as $highscore) {
                $highscore->{$type->name.'_rank'} = $rank;
                $highscore->save();
                $bar->advance();
                $rank++;
            }
        });
        $this->info("\nAll alliance highscores for type $type->name completed!\n");
    }
}
