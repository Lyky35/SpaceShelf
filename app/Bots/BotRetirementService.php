<?php

namespace OGame\Bots;

use Illuminate\Support\Facades\Log;
use OGame\Factories\PlayerServiceFactory;
use OGame\Models\Alliance;
use OGame\Models\AllianceMember;
use OGame\Models\Bot;
use OGame\Models\EspionageReport;
use OGame\Models\Highscore;
use OGame\Models\Message;
use OGame\Models\User;
use Throwable;

/**
 * Permanently deletes a bot account (population lifecycle: lapsed bots that
 * went permanently inactive eventually get purged like any abandoned one).
 *
 * PlayerService::delete() covers the account bulk: planets, queues, every
 * fleet leg touching its worlds (including enemy fleets inbound on them —
 * those flights die with the target), messages, highscore and tech rows;
 * the remaining user-level tables (bans, notes, alliances, unions, claims,
 * directives, ...) cascade at the database level. Two gaps are closed here:
 * espionage reports ABOUT the bot pin its user with a RESTRICT foreign key,
 * and messages referencing those reports pin the reports — so both must go
 * before the user row can leave.
 */
class BotRetirementService
{
    public function __construct(
        private PlayerServiceFactory $playerServiceFactory,
        private BotRegistry $botRegistry,
    ) {
    }

    /**
     * Delete one bot's whole account; the bots table row cascades off the
     * user foreign key.
     *
     * @param Bot $bot
     * @return bool Whether the account was fully deleted.
     */
    public function retire(Bot $bot): bool
    {
        $userId = (int) $bot->user_id;

        if (!User::whereKey($userId)->exists()) {
            // The account is already gone under the bot row; just sweep the
            // orphaned meta row.
            $bot->delete();
            $this->botRegistry->forgetBotUserIdsCache();

            return false;
        }

        $player = $this->playerServiceFactory->make($userId, true);

        try {
            // Bot-founded alliances cascade away with their founder's user
            // row (alliances.founder_user_id onDelete cascade), so hand the
            // alliance to its top remaining member first — or disband it
            // when the retiring bot stands alone.
            $this->handOffFounderAlliances($userId);

            $reportIds = EspionageReport::where('planet_user_id', $userId)->pluck('id');

            if ($reportIds->isNotEmpty()) {
                Message::whereIn('espionage_report_id', $reportIds)->delete();
                EspionageReport::whereIn('id', $reportIds)->delete();
            }

            $player->delete();

            $this->botRegistry->forgetBotUserIdsCache();

            Log::info(sprintf('SpaceShelf bot %d (user %d) retired: account deleted.', $bot->id, $userId));

            return true;
        } catch (Throwable $e) {
            Log::error(sprintf('SpaceShelf bot %d retirement failed: %s', $bot->id, $e->getMessage()));

            return false;
        }
    }

    /**
     * Hand off (or disband) any alliance founded by this bot before its
     * account leaves. The alliances row cascades off founder_user_id, so a
     * founding bot that simply vanished would take its whole alliance with
     * it. Successor is the remaining member with the best general score.
     *
     * Deliberately mirrors AllianceService::passOnAlliance()'s writes minus
     * its right-hand permission gate — this is bot housekeeping, not a
     * player-initiated transfer.
     */
    private function handOffFounderAlliances(int $userId): void
    {
        $alliances = Alliance::query()->where('founder_user_id', $userId)->get();

        foreach ($alliances as $alliance) {
            $successors = AllianceMember::query()
                ->where('alliance_id', $alliance->id)
                ->where('user_id', '!=', $userId)
                ->get();

            if ($successors->isEmpty()) {
                // Members' users.alliance_id is cleared by the FK set-null.
                Alliance::destroy($alliance->id);

                Log::info(sprintf('Bot alliance %d disbanded: founding bot retired alone.', $alliance->id));

                continue;
            }

            $best = $successors->first();
            $bestScore = (int) Highscore::query()->where('player_id', $best->user_id)->value('general');

            foreach ($successors as $candidate) {
                $score = (int) Highscore::query()->where('player_id', $candidate->user_id)->value('general');

                if ($score > $bestScore || ($score === $bestScore && $candidate->user_id < $best->user_id)) {
                    $best = $candidate;
                    $bestScore = $score;
                }
            }

            $alliance->founder_user_id = (int) $best->user_id;
            $alliance->save();

            // Founder status is rank-less in this model; strip the custom
            // rank from the new founder (same as passOnAlliance).
            if ($best->rank_id !== null) {
                $best->rank_id = null;
                $best->save();
            }

            Log::info(sprintf(
                'Bot alliance %d passed from retiring bot %d to member %d.',
                $alliance->id,
                $userId,
                $best->user_id
            ));
        }
    }
}
