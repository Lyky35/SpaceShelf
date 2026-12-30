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
use OGame\Models\FleetMission;
use OGame\Models\Highscore;
use OGame\Models\Planet;
use OGame\Models\User;
use OGame\Services\AllianceClassService;
use OGame\Services\AllianceService;
use OGame\Services\DiplomacyService;

/**
 * Founds alliances for bot groups (fork-original, best-effort — NOT a
 * documented vanilla mechanic; see docs/DIPLOMACY-PLAN.md step D-7).
 *
 * Two founding paths run in one pass per scheduler cycle and share the
 * claimed-bot set:
 *
 * 1. Shared war enemy: every enabled, active, alliance-less bot that is at
 *    war with the same enemy forms a group; groups large enough and rich
 *    enough found an alliance led by their highest-scoring member.
 * 2. Victimization: a bot hit by an arrived attack/ACS mission from a
 *    STRONGER account inside the configured window seeks a defensive pact.
 *    Victims attacked by the same enemy found jointly; a victim left over
 *    (no qualifying group, or a group under the size/score bars) founds
 *    alone when allow_solo is on. Victimization pacts recruit non-raiding
 *    peers of similar or lower score instead of the enemy-of-enemy pipeline.
 *
 * Alliances are led by their highest-scoring member, with a themed identity
 * (see AllianceNameGenerator) and a three-rank ladder that members are
 * sorted into by combined general + military score thirds.
 *
 * The same scheduler cycle also runs the inactive-member sweep: every
 * bot-founded alliance removes members that went quiet — bots on a
 * population hiatus and humans past the inactivity window — so alliances
 * do not carry dead weight (see runInactiveMemberSweep()).
 */
class BotAllianceService
{
    /** FleetMission types that count as a raid (mirrors WarPolicy). */
    private const MISSION_TYPE_ATTACK = 1;
    private const MISSION_TYPE_ACS_ATTACK = 2;

    /** Value stored in alliances.founding_path for victimization pacts. */
    public const FOUNDING_PATH_VICTIMIZATION = 'victimization';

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
            ->map(fn (int|string $id): int => (int) $id)
            ->all();

        // Bots claimed by an earlier group this cycle must not be founded
        // into a second alliance. Shared across both founding paths below.
        $claimed = [];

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

        // Victimization path: bots hit by a stronger attacker band together
        // per attacker and found jointly; leftovers found solo when allowed.
        if (config('bots.alliance.victimization.enabled', true)) {
            $victimResult = $this->foundVictimAlliances($unalliedBotIds, $claimed, $minGroupSize, $minFoundScore);
            $result['alliances'] += $victimResult['alliances'];
            $result['members'] += $victimResult['members'];
        }

        // Keep the invitation pipeline warm for every bot alliance, including
        // ones founded in earlier cycles (D-8): war-path alliances recruit
        // enemy-of-enemy accounts, victimization pacts recruit non-raiding
        // peers of similar or lower score.
        $botAlliances = Alliance::query()->whereIn('founder_user_id', $botUserIds)->get();
        foreach ($botAlliances as $botAlliance) {
            try {
                $result['invited'] += $botAlliance->founding_path === self::FOUNDING_PATH_VICTIMIZATION
                    ? $this->inviteVictimizationPeers($botAlliance)
                    : $this->inviteWarPartners($botAlliance);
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

        if (count($memberIds) >= (int) config('bots.alliance.max_members', 24)) {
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
     * Victimization founding pass: alliance-less bots hit by an arrived
     * attack/ACS mission from a STRONGER account inside the configured window
     * band together per attacker and found jointly; victims left over (no
     * qualifying group, or a group under the size/score bars) found alone
     * when allow_solo is on. Mutates $claimed so no bot is founded into two
     * alliances in one pass.
     *
     * @param array<int, int> $unalliedBotIds
     * @param array<int, true> $claimed
     * @return array{alliances: int, members: int}
     */
    private function foundVictimAlliances(array $unalliedBotIds, array &$claimed, int $minGroupSize, int $minFoundScore): array
    {
        $result = ['alliances' => 0, 'members' => 0];

        $windowDays = max(1, (int) config('bots.alliance.victimization.attack_window_days', 7));
        $strongerFactor = (float) config('bots.alliance.victimization.attacker_stronger_factor', 1.0);
        $allowSolo = (bool) config('bots.alliance.victimization.allow_solo', true);
        $since = now()->subDays($windowDays)->timestamp;

        $planetOwner = Planet::query()
            ->whereIn('user_id', $unalliedBotIds)
            ->pluck('user_id', 'id');

        if ($planetOwner->isEmpty()) {
            return $result;
        }

        // Arrived attack/ACS missions aimed at the unallied bots' planets.
        $rows = FleetMission::query()
            ->whereIn('planet_id_to', $planetOwner->keys()->all())
            ->whereIn('mission_type', [self::MISSION_TYPE_ATTACK, self::MISSION_TYPE_ACS_ATTACK])
            ->where('time_arrival', '<=', now()->timestamp)
            ->where('time_arrival', '>=', $since)
            ->get(['user_id', 'planet_id_to']);

        if ($rows->isEmpty()) {
            return $result;
        }

        $scores = Highscore::query()
            ->whereIn('player_id', $unalliedBotIds)
            ->pluck('general', 'player_id');

        // Deduped (victim => stronger attacker ids) pairs from the mission rows.
        $pairs = [];
        $attackerIds = [];
        foreach ($rows as $row) {
            $victimId = (int) $planetOwner[$row->planet_id_to];
            $attackerId = (int) $row->user_id;

            if ($attackerId === $victimId || isset($claimed[$victimId])) {
                continue;
            }

            $pairs[$victimId][$attackerId] = true;
            $attackerIds[$attackerId] = true;
        }

        if ($pairs === []) {
            return $result;
        }

        $attackerScores = Highscore::query()
            ->whereIn('player_id', array_keys($attackerIds))
            ->pluck('general', 'player_id');

        /** @var array<int, array<int, true>> $attackerVictims */
        $attackerVictims = [];
        /** @var array<int, true> $attackedVictims */
        $attackedVictims = [];

        foreach ($pairs as $victimId => $attackers) {
            $victimScore = (int) ($scores[$victimId] ?? 0);

            foreach (array_keys($attackers) as $attackerId) {
                $attackerScore = (int) ($attackerScores[$attackerId] ?? 0);

                // "Stronger" is strict: the attacker must out-score the victim
                // by the configured factor (1.0 = any stronger attacker).
                if ($attackerScore <= $victimScore * $strongerFactor) {
                    continue;
                }

                $attackerVictims[$attackerId][$victimId] = true;
                $attackedVictims[$victimId] = true;
            }
        }

        // Largest shared-attacker groups first; a victim claimed by an earlier
        // group drops out of the later ones.
        uasort($attackerVictims, static fn (array $a, array $b): int => count($b) <=> count($a));

        foreach ($attackerVictims as $victimIds) {
            $candidates = [];
            $combinedScore = 0;

            foreach (array_keys($victimIds) as $victimId) {
                if (isset($claimed[$victimId])) {
                    continue;
                }

                // Fresh re-read: the bot may have joined an alliance through
                // a player invite or an earlier group in this same pass.
                $user = User::find($victimId);
                if ($user === null || $user->alliance_id !== null) {
                    continue;
                }

                $candidates[$victimId] = (int) ($scores[$victimId] ?? 0);
                $combinedScore += $candidates[$victimId];
            }

            if (count($candidates) < $minGroupSize || $combinedScore < $minFoundScore) {
                continue;
            }

            try {
                $joined = $this->foundAlliance($candidates, self::FOUNDING_PATH_VICTIMIZATION);
                $result['alliances']++;
                $result['members'] += $joined;

                foreach (array_keys($candidates) as $victimId) {
                    $claimed[$victimId] = true;
                }
            } catch (Exception $e) {
                Log::error('Bot victimization alliance founding failed', ['error' => $e->getMessage()]);
            }
        }

        if (!$allowSolo) {
            return $result;
        }

        // Leftover victims found alone — their own general score still has to
        // clear the founding bar.
        foreach ($unalliedBotIds as $botUserId) {
            if (isset($claimed[$botUserId]) || !isset($attackedVictims[$botUserId])) {
                continue;
            }

            $user = User::find($botUserId);
            if ($user === null || $user->alliance_id !== null) {
                continue;
            }

            $score = (int) ($scores[$botUserId] ?? 0);
            if ($score < $minFoundScore) {
                continue;
            }

            try {
                $joined = $this->foundAlliance([$botUserId => $score], self::FOUNDING_PATH_VICTIMIZATION);
                $result['alliances']++;
                $result['members'] += $joined;
                $claimed[$botUserId] = true;
            } catch (Exception $e) {
                Log::error('Bot solo victimization alliance founding failed', ['error' => $e->getMessage()]);
            }
        }

        return $result;
    }

    /**
     * Invite pool for a victimization pact: alliance-less accounts that never
     * sent an attack/ACS mission to any member planet, score within the
     * founder's band (floor factor .. founder score), and are not at war with
     * any member. Strongest band first, capped at the pending-invite and
     * membership limits like the war-partner pass.
     *
     * @param Alliance $alliance
     * @return int invitations sent this pass
     */
    public function inviteVictimizationPeers(Alliance $alliance): int
    {
        $memberIds = AllianceMember::query()
            ->where('alliance_id', $alliance->id)
            ->pluck('user_id')
            ->map(fn (int|string $id): int => (int) $id)
            ->all();

        if (count($memberIds) >= (int) config('bots.alliance.max_members', 24)) {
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

        $founderScore = (int) Highscore::query()->where('player_id', $alliance->founder_user_id)->value('general');
        $floorScore = (int) floor($founderScore * (float) config('bots.alliance.victimization.invitee_score_floor_factor', 0.5));

        // Accounts that ever sent an attack/ACS mission to a member planet
        // have raided the pact — out of the pool.
        $memberPlanetIds = Planet::query()->whereIn('user_id', $memberIds)->pluck('id')->all();
        $raiderIds = $memberPlanetIds === [] ? [] : FleetMission::query()
            ->whereIn('planet_id_to', $memberPlanetIds)
            ->whereIn('mission_type', [self::MISSION_TYPE_ATTACK, self::MISSION_TYPE_ACS_ATTACK])
            ->distinct()
            ->pluck('user_id')
            ->map(fn (int|string $id): int => (int) $id)
            ->all();

        // Score-band peers, closest to the founder first.
        $candidateIds = Highscore::query()
            ->join('users', 'users.id', '=', 'highscores.player_id')
            ->whereNull('users.alliance_id')
            ->where('highscores.general', '>=', $floorScore)
            ->where('highscores.general', '<=', $founderScore)
            ->orderByDesc('highscores.general')
            ->limit(max(1, (int) config('bots.alliance.victimization.invite_candidate_limit', 50)))
            ->pluck('highscores.player_id')
            ->map(fn (int|string $id): int => (int) $id)
            ->all();

        // Never re-invite anyone this alliance has already asked (any status).
        $alreadyInvited = AllianceInvitation::query()
            ->where('alliance_id', $alliance->id)
            ->pluck('user_id')
            ->map(fn (int|string $id): int => (int) $id)
            ->all();

        // Active war enemies of any member block the invite.
        $memberEnemies = $this->diplomacyService->warPartnersOfUserIds($memberIds);

        $invited = 0;
        foreach ($candidateIds as $targetId) {
            if ($invited >= $slots) {
                break;
            }
            if (in_array($targetId, $alreadyInvited, true)
                || in_array($targetId, $raiderIds, true)
                || in_array($targetId, $memberEnemies, true)) {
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
     * A bot invited by a bot alliance joins on its next heartbeat: war-path
     * alliances require the shared war enemy to still hold (still at war with
     * one of the alliance's enemies, and not itself at war with any member),
     * victimization pacts only require the join gate — score at or below the
     * founder's and no war with any member. The raid check already ran when
     * the invite was sent.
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

            $joins = $alliance->founding_path === self::FOUNDING_PATH_VICTIMIZATION
                ? $this->allianceService->botAllianceJoinGateReason($user, $alliance) === null
                : $this->sharesWarEnemyWith((int) $user->id, $alliance);

            if (!$joins) {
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
     * @param string|null $foundingPath Marker stored in alliances.founding_path
     *        (self::FOUNDING_PATH_VICTIMIZATION for victimization pacts, null
     *        for the shared-war-enemy / legacy path).
     * @return int Number of members that joined (excluding the founder).
     * @throws Exception
     */
    private function foundAlliance(array $candidates, string|null $foundingPath = null): int
    {
        arsort($candidates);
        $founderId = (int) array_key_first($candidates);

        $draw = $this->nameGenerator->generate();
        $alliance = $this->allianceService->createAlliance($founderId, $draw['tag'], $draw['name'], $foundingPath);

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
                app(AllianceClassService::class)->saveMembership($user);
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

    /**
     * Inactive-member sweep (fork-original, best-effort — NOT documented
     * upstream): remove members that went quiet from every bot-founded
     * alliance so alliances do not carry dead weight. Bots on a population
     * hiatus (the inactive_since flag — bots keep no login clock) and humans
     * past the configured window without any recorded activity (users.time;
     * an unset clock counts as never active) are kicked by their founder.
     * Humans in vacation mode are never swept. The founder anchors the
     * alliance and is never removed; a founderless (dangling) alliance has
     * no kicking authority and is skipped. Runs once per bot diplomacy cycle
     * (spaceshelf:bot:diplomacy), not per bot.
     *
     * @return array{removed: int} Members removed this pass
     */
    public function runInactiveMemberSweep(): array
    {
        $result = ['removed' => 0];

        if (!config('bots.alliance.enabled', true)
            || !config('bots.alliance.inactive_sweep.enabled', true)) {
            return $result;
        }

        $playerDays = max(1, (int) config('bots.alliance.inactive_sweep.player_days', 7));
        $playerCutoff = now()->getTimestamp() - $playerDays * 86400;

        $botUserIds = $this->botRegistry->botUserIds();
        if ($botUserIds === []) {
            return $result;
        }

        $alliances = Alliance::query()
            ->whereIn('founder_user_id', $botUserIds)
            ->get();

        foreach ($alliances as $alliance) {
            try {
                $result['removed'] += $this->sweepAlliance($alliance, $playerCutoff);
            } catch (Exception $e) {
                Log::error('Bot alliance inactive sweep failed', [
                    'alliance_id' => $alliance->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $result;
    }

    /**
     * Kick the inactive members of one alliance through its founder. The
     * founder itself is skipped (it anchors the alliance and kickMember
     * refuses it anyway); a memberless alliance is a no-op.
     *
     * @param int $playerCutoff Unix timestamp; humans at or below it are inactive
     * @return int Members removed
     */
    private function sweepAlliance(Alliance $alliance, int $playerCutoff): int
    {
        $members = AllianceMember::query()
            ->where('alliance_id', $alliance->id)
            ->get();

        if ($members->isEmpty()) {
            return 0;
        }

        $founderId = (int) $alliance->founder_user_id;

        // kickMember needs the founder's membership for its permission check
        // (the founder implicitly carries every permission). A dangling
        // founder leaves no kicking authority in a bot alliance — no rank
        // carries kick_user — so the alliance is skipped until that closes.
        $founderIsMember = $members->contains(
            static fn (AllianceMember $member): bool => (int) $member->user_id === $founderId
        );

        if (!$founderIsMember) {
            return 0;
        }

        $removed = 0;

        foreach ($members as $member) {
            $memberId = (int) $member->user_id;

            if ($memberId === $founderId || !$this->isMemberInactive($memberId, $playerCutoff)) {
                continue;
            }

            try {
                $this->allianceService->kickMember($alliance->id, $memberId, $founderId);
                $removed++;

                Log::info(sprintf('Bot alliance %d removed inactive member %d.', $alliance->id, $memberId));
            } catch (Exception $e) {
                Log::error('Bot alliance inactive kick failed', [
                    'alliance_id' => $alliance->id,
                    'member_user_id' => $memberId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $removed;
    }

    /**
     * Whether a member is inactive: bots on a population hiatus (the
     * inactive_since flag — bots keep no login clock, their user.time is
     * never refreshed), humans past the cutoff without any recorded
     * activity (users.time; an unset clock counts as never active). Humans
     * in vacation mode are never inactive — vacation pauses the account,
     * it is not silence (mirrors PlayerService::isVacationMode()).
     *
     * @param int $playerCutoff Unix timestamp; humans at or below it are inactive
     */
    private function isMemberInactive(int $userId, int $playerCutoff): bool
    {
        $bot = Bot::query()->where('user_id', $userId)->first(['inactive_since']);

        if ($bot !== null) {
            return $bot->inactive_since !== null;
        }

        $user = User::where('id', $userId)->first(['time', 'vacation_mode']);

        if ($user === null) {
            // The user_id foreign key cascades, so this is unreachable in
            // practice; treat a vanished account as inactive regardless.
            return true;
        }

        if ($user->vacation_mode) {
            return false;
        }

        return (int) $user->time <= $playerCutoff;
    }
}
