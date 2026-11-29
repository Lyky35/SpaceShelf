<?php

namespace OGame\Bots;

use Exception;
use Illuminate\Support\Facades\Log;
use OGame\Models\AllianceMember;
use OGame\Models\AllianceRank;
use OGame\Models\DiplomacyState;
use OGame\Models\Highscore;
use OGame\Models\User;
use OGame\Services\AllianceService;

/**
 * Founds alliances for bot groups that share a war enemy (fork-original,
 * best-effort — NOT a documented vanilla mechanic; see docs/DIPLOMACY-PLAN.md
 * step D-7).
 *
 * One pass per scheduler cycle: every enabled, active, alliance-less bot
 * that is at war with the same enemy forms a group; groups large enough and
 * rich enough found an alliance led by their highest-scoring member, with a
 * themed identity (see AllianceNameGenerator) and a three-rank ladder that
 * members are sorted into by combined general + military score thirds.
 */
class BotAllianceService
{
    public function __construct(
        private BotRegistry $botRegistry,
        private AllianceService $allianceService,
        private AllianceNameGenerator $nameGenerator,
    ) {
    }

    /**
     * Run one founding pass.
     *
     * @return array{alliances: int, members: int} Founded alliance count and
     *                                              total bots that joined them.
     */
    public function runFoundingPass(): array
    {
        $result = ['alliances' => 0, 'members' => 0];

        if (!config('bots.alliance.enabled', true)) {
            return $result;
        }

        $minGroupSize = max(2, (int) config('bots.alliance.min_group_size', 2));
        $minFoundScore = (int) config('bots.alliance.min_found_score', 5000);

        // Enabled, active (not on population hiatus) bots that have no alliance.
        $botUserIds = $this->botRegistry->botUserIds();
        if ($botUserIds === []) {
            return $result;
        }

        $unalliedBotIds = User::query()
            ->whereIn('id', $botUserIds)
            ->whereNull('alliance_id')
            ->whereIn('id', function ($query): void {
                $query->select('user_id')
                    ->from('bots')
                    ->where('enabled', true)
                    ->whereNull('inactive_since');
            })
            ->pluck('id')
            ->all();

        if (count($unalliedBotIds) < $minGroupSize) {
            return $result;
        }

        // Group unallied bots by the enemy they are at war with (active wars
        // only; expired rows are neutralised by the scheduler).
        $groups = [];
        $warRows = DiplomacyState::query()
            ->where('state', DiplomacyState::STATE_WAR)
            ->where('war_expires_at', '>', now())
            ->get();

        foreach ($warRows as $row) {
            $sides = [$row->user_a_id => $row->user_b_id, $row->user_b_id => $row->user_a_id];
            foreach ($sides as $botSide => $enemyId) {
                if (in_array($botSide, $unalliedBotIds, true)) {
                    $groups[$enemyId][] = $botSide;
                }
            }
        }

        // Bots claimed by an earlier group this cycle must not be founded
        // into a second alliance.
        $claimed = [];

        foreach ($groups as $botIds) {
            $candidates = [];
            $combinedScore = 0;

            foreach (array_unique($botIds) as $botUserId) {
                if (isset($claimed[$botUserId])) {
                    continue;
                }

                // Fresh re-read: the bot may have joined an alliance through
                // a player invite or an earlier group in this same pass.
                $user = User::find($botUserId);
                if ($user === null || $user->alliance_id !== null) {
                    continue;
                }

                $score = (int) Highscore::query()->where('player_id', $botUserId)->value('general');
                $candidates[$botUserId] = $score;
                $combinedScore += $score;
            }

            if (count($candidates) < $minGroupSize || $combinedScore < $minFoundScore) {
                continue;
            }

            try {
                $joined = $this->foundAlliance($candidates);
                $result['alliances']++;
                $result['members'] += $joined;

                foreach (array_keys($candidates) as $botUserId) {
                    $claimed[$botUserId] = true;
                }
            } catch (Exception $e) {
                Log::error('Bot alliance founding failed', ['error' => $e->getMessage()]);
            }
        }

        return $result;
    }

    /**
     * Found one bot alliance: the highest-scoring bot becomes founder, the
     * rest join sorted into the rank ladder by score thirds.
     *
     * @param array<int, int> $candidates Bot user id => general score
     * @return int Number of members that joined (excluding the founder).
     * @throws Exception
     */
    private function foundAlliance(array $candidates): int
    {
        arsort($candidates);
        $founderId = (int) array_key_first($candidates);

        $draw = $this->nameGenerator->generate();
        $alliance = $this->allianceService->createAlliance($founderId, $draw['tag'], $draw['name']);

        // Rank ladder (strongest first). The top rank deliberately carries
        // right_hand as well: passOnAlliance() in the retirement hand-off
        // (BotRetirementService) requires it from the inheriting member.
        $suffix = $this->suffixOf($draw['name']);
        [$topName, $midName, $lowName] = $this->nameGenerator->rankNames($suffix);

        $topRank = $this->allianceService->createRank($alliance->id, $topName, [
            AllianceRank::PERMISSION_SEE_APPLICATIONS,
            AllianceRank::PERMISSION_EDIT_APPLICATIONS,
            AllianceRank::PERMISSION_SEE_MEMBERS,
            AllianceRank::PERMISSION_INVITE_USERS,
            AllianceRank::PERMISSION_MANAGE_ALLY,
            AllianceRank::PERMISSION_RIGHT_HAND,
        ], $founderId);

        $midRank = $this->allianceService->createRank($alliance->id, $midName, [
            AllianceRank::PERMISSION_SEE_APPLICATIONS,
            AllianceRank::PERMISSION_SEE_MEMBERS,
        ], $founderId);

        $lowRank = $this->allianceService->createRank($alliance->id, $lowName, [], $founderId);

        // Remaining members are sorted by combined general + military score
        // and cut into thirds: strongest make up the command rank.
        unset($candidates[$founderId]);
        $membersByPower = [];
        foreach (array_keys($candidates) as $botUserId) {
            $highscore = Highscore::query()->where('player_id', $botUserId)->first();
            $power = (int) ($highscore->general ?? 0) + (int) ($highscore->military ?? 0);
            $membersByPower[$botUserId] = $power;
        }
        arsort($membersByPower);

        $memberIds = array_keys($membersByPower);
        $third = max(1, (int) ceil(count($memberIds) / 3));

        foreach ($memberIds as $index => $botUserId) {
            $rank = match (true) {
                $index < $third => $topRank,
                $index < 2 * $third => $midRank,
                default => $lowRank,
            };

            AllianceMember::create([
                'alliance_id' => $alliance->id,
                'user_id' => $botUserId,
                'rank_id' => $rank->id,
                'joined_at' => now(),
            ]);

            $user = User::find($botUserId);
            if ($user !== null) {
                $user->alliance_id = $alliance->id;
                $user->save();
            }
        }

        return count($memberIds);
    }

    /**
     * Second word of the generated alliance name (the family suffix the
     * rank names borrow).
     *
     * @param string $name
     * @return string
     */
    private function suffixOf(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];

        return count($parts) >= 2 ? (string) end($parts) : $name;
    }
}
