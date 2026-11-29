<?php

namespace OGame\Bots;

use Exception;
use Illuminate\Support\Facades\Log;
use OGame\Models\Alliance;
use OGame\Models\AllianceInvitation;
use OGame\Models\AllianceMember;
use OGame\Models\AllianceRank;
use OGame\Models\Bot;
use OGame\Models\DiplomacyState;
use OGame\Models\Highscore;
use OGame\Models\User;
use OGame\Services\AllianceService;
use OGame\Services\DiplomacyService;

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
        private DiplomacyService $diplomacyService,
    ) {
    }

    /**
     * Run one founding pass.
     *
     * @return array{alliances: int, members: int, invited: int} Founded
     *         alliance count, bots enrolled, and invitations sent.
     */
    public function runFoundingPass(): array
    {
        $result = ['alliances' => 0, 'members' => 0, 'invited' => 0];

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

        if (count($unalliedBotIds) >= $minGroupSize) {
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
        }

        // Keep the invitation pipeline warm for every bot alliance, including
        // ones founded in earlier cycles (D-8): targets are alliance-less
        // accounts that share a war enemy with the alliance.
        $botAlliances = Alliance::query()->whereIn('founder_user_id', $botUserIds)->get();
        foreach ($botAlliances as $botAlliance) {
            try {
                $result['invited'] += $this->inviteWarPartners($botAlliance);
            } catch (Exception $e) {
                Log::error('Bot alliance invite pass failed', [
                    'alliance_id' => $botAlliance->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $result;
    }

    /**
     * Invite alliance-less accounts that share a war enemy with this bot
     * alliance (two hops on the war graph: member -> enemy -> enemy's other
     * war partners). Capped at the pending-invite and membership limits.
     *
     * @param Alliance $alliance
     * @return int invitations sent this pass
     */
    public function inviteWarPartners(Alliance $alliance): int
    {
        $memberIds = AllianceMember::query()
            ->where('alliance_id', $alliance->id)
            ->pluck('user_id')
            ->map(fn (int|string $id): int => (int) $id)
            ->all();

        if (count($memberIds) >= (int) config('bots.alliance.max_members', 16)) {
            return 0;
        }

        $pendingInvites = AllianceInvitation::query()
            ->where('alliance_id', $alliance->id)
            ->where('status', AllianceInvitation::STATUS_PENDING)
            ->count();

        $slots = max(0, (int) config('bots.alliance.max_invites', 12) - $pendingInvites);
        if ($slots === 0) {
            return 0;
        }

        $enemies = $this->diplomacyService->warPartnersOfUserIds($memberIds);
        if ($enemies === []) {
            return 0;
        }

        $candidateIds = $this->diplomacyService->warPartnersOfUserIds($enemies);
        $candidateIds = array_values(array_diff($candidateIds, $memberIds, $enemies));
        if ($candidateIds === []) {
            return 0;
        }

        // Never re-invite anyone this alliance has already asked (any status).
        $alreadyInvited = AllianceInvitation::query()
            ->where('alliance_id', $alliance->id)
            ->pluck('user_id')
            ->map(fn (int|string $id): int => (int) $id)
            ->all();

        $invited = 0;
        foreach ($candidateIds as $targetId) {
            if ($invited >= $slots) {
                break;
            }
            if (in_array($targetId, $alreadyInvited, true)) {
                continue;
            }

            $target = User::find($targetId);
            if ($target === null || $target->alliance_id !== null) {
                continue;
            }

            try {
                $this->allianceService->inviteToAlliance(
                    (int) $alliance->founder_user_id,
                    (int) $alliance->id,
                    (int) $targetId
                );
                $invited++;
            } catch (Exception) {
                // Cooldown, self-invite, race — skip this candidate.
                continue;
            }
        }

        return $invited;
    }

    /**
     * Per-heartbeat alliance duties for a bot (D-8): auto-accept pending
     * invitations from bot alliances as long as the shared war enemy still
     * holds, and review pending applications when the bot runs (or holds
     * application rights in) a bot alliance.
     */
    public function runHeartbeatDuties(Bot $bot): void
    {
        $user = User::find((int) $bot->user_id);
        if ($user === null) {
            return;
        }

        $this->respondToBotAllianceInvitations($user);
        $this->reviewPendingApplications($user);
        $this->maybeLeaveAlliance($bot, $user);
    }

    /**
     * A bot invited by a bot alliance joins on its next heartbeat while the
     * casus belli is still fresh (still at war with one of the alliance's
     * enemies, and not itself at war with any member).
     */
    private function respondToBotAllianceInvitations(User $user): void
    {
        $invitations = AllianceInvitation::query()
            ->where('user_id', $user->id)
            ->where('status', AllianceInvitation::STATUS_PENDING)
            ->get();

        foreach ($invitations as $invitation) {
            $alliance = Alliance::find($invitation->alliance_id);
            if ($alliance === null || !$this->allianceService->isBotAlliance($alliance)) {
                continue;
            }

            if (!$this->sharesWarEnemyWith((int) $user->id, $alliance)) {
                continue;
            }

            try {
                $this->allianceService->respondToInvitation((int) $invitation->id, (int) $user->id, true);
            } catch (Exception $e) {
                Log::error('Bot invitation auto-accept failed', [
                    'bot_user_id' => $user->id,
                    'invitation_id' => $invitation->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Bot founders/officers review pending applications with the join gates:
     * qualifying players are accepted, the rest rejected (both notify the
     * applicant through the standard game messages).
     */
    private function reviewPendingApplications(User $user): void
    {
        if ($user->alliance_id === null) {
            return;
        }

        $alliance = Alliance::find($user->alliance_id);
        if ($alliance === null || !$this->allianceService->isBotAlliance($alliance)) {
            return;
        }

        $member = $this->allianceService->getAllianceMember((int) $alliance->id, (int) $user->id);
        if ($member === null || !$member->hasPermission(AllianceRank::PERMISSION_EDIT_APPLICATIONS)) {
            return;
        }

        foreach ($this->allianceService->getPendingApplications((int) $alliance->id) as $application) {
            $applicant = User::find($application->user_id);
            if ($applicant === null) {
                continue;
            }

            $gateReason = $this->allianceService->botAllianceJoinGateReason($applicant, $alliance);

            try {
                if ($gateReason === null) {
                    $this->allianceService->acceptApplication((int) $application->id, (int) $user->id);
                } else {
                    $this->allianceService->rejectApplication((int) $application->id, (int) $user->id);
                }
            } catch (Exception $e) {
                Log::error('Bot application review failed', [
                    'bot_user_id' => $user->id,
                    'application_id' => $application->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Whether the account shares an active war enemy with the alliance
     * without itself being at war with any member.
     */
    private function sharesWarEnemyWith(int $userId, Alliance $alliance): bool
    {
        $memberIds = AllianceMember::query()
            ->where('alliance_id', $alliance->id)
            ->pluck('user_id')
            ->map(fn (int|string $id): int => (int) $id)
            ->all();

        if ($this->diplomacyService->atWarWithAnyOf($userId, $memberIds)) {
            return false;
        }

        $ownEnemies = $this->diplomacyService->warPartnersOfUserIds([$userId]);
        $groupEnemies = $this->diplomacyService->warPartnersOfUserIds($memberIds);

        return count(array_intersect($ownEnemies, $groupEnemies)) > 0;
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

    /**
     * Leaving rule (D-9): members of a bot alliance outside the top-N by
     * general score roll a small chance to quit every few days on their
     * heartbeat. Founders and the top-ranked core never roll — the dice
     * clock stays untouched for them.
     */
    private function maybeLeaveAlliance(Bot $bot, User $user): void
    {
        if ($user->alliance_id === null) {
            return;
        }

        $alliance = Alliance::find($user->alliance_id);
        if ($alliance === null || !$this->allianceService->isBotAlliance($alliance)) {
            return;
        }

        // The founder anchors the alliance; only plain members ever leave.
        if ((int) $alliance->founder_user_id === (int) $user->id) {
            return;
        }

        // Rank all members by general score; the protected core never rolls.
        $scores = [];
        foreach (AllianceMember::query()->where('alliance_id', $alliance->id)->get() as $member) {
            $scores[(int) $member->user_id] = (int) Highscore::query()->where('player_id', $member->user_id)->value('general');
        }
        arsort($scores);

        $protected = max(1, (int) config('bots.alliance.leave_top_protected', 6));
        $position = array_search((int) $user->id, array_keys($scores), true);

        if ($position !== false && $position < $protected) {
            return;
        }

        // Per-bot dice clock: a fresh roll only every leave_roll_days.
        $rollDays = max(1, (int) config('bots.alliance.leave_roll_days', 7));
        $lastRoll = $bot->last_alliance_leave_roll_at;

        if ($lastRoll !== null && $lastRoll->gt(now()->subDays($rollDays))) {
            return;
        }

        Bot::query()->whereKey($bot->id)->update(['last_alliance_leave_roll_at' => now()]);
        $bot->last_alliance_leave_roll_at = now();

        $chance = (float) config('bots.alliance.leave_chance', 0.1);
        if (mt_rand(1, 100) > (int) round($chance * 100)) {
            return;
        }

        try {
            $this->allianceService->leaveAlliance((int) $user->id);

            Log::info(sprintf('Bot %d left bot alliance %d on the periodic leaving roll.', $user->id, $alliance->id));
        } catch (Exception $e) {
            Log::error('Bot alliance leaving roll failed', [
                'bot_user_id' => $user->id,
                'alliance_id' => $alliance->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
