<?php

namespace OGame\Services;

use Exception;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use OGame\Models\DiplomacyState;
use OGame\Models\User;

/**
 * Fork-original diplomacy layer between player accounts (best-effort design,
 * NOT documented upstream — vanilla OGame has no neutral/war states).
 *
 * State is stored per account pair in canonical order (user_a_id < user_b_id).
 * Alliances are not stored here: pairs sharing an alliance short-circuit to
 * "part of alliance" and can never hold a neutral/war state.
 */
class DiplomacyService
{
    public const STATUS_NEUTRAL = 'neutral';
    public const STATUS_WAR = 'war';
    public const STATUS_PART_OF_ALLIANCE = 'part_of_alliance';

    /**
     * Request-level cache of raw state ints keyed by "a:b" canonical pair.
     *
     * @var array<string, int>
     */
    private array $stateCache = [];

    /**
     * DiplomacyService constructor.
     *
     * @param AllianceService $allianceService
     */
    public function __construct(private AllianceService $allianceService)
    {
    }

    /**
     * Human-facing diplomatic status for a pair of accounts. Alliance mates
     * always short-circuit — their personal state is never relevant.
     *
     * @param int $userOne
     * @param int $userTwo
     * @return string One of the STATUS_* constants
     */
    public function statusFor(int $userOne, int $userTwo): string
    {
        if ($userOne === $userTwo) {
            return self::STATUS_PART_OF_ALLIANCE;
        }

        if ($this->allianceService->arePlayersInSameAlliance($userOne, $userTwo)) {
            return self::STATUS_PART_OF_ALLIANCE;
        }

        return $this->stateFor($userOne, $userTwo) === DiplomacyState::STATE_WAR
            ? self::STATUS_WAR
            : self::STATUS_NEUTRAL;
    }

    /**
     * Whether the two accounts are currently at war (alliance-mates never are).
     *
     * @param int $userOne
     * @param int $userTwo
     * @return bool
     */
    public function atWar(int $userOne, int $userTwo): bool
    {
        return $this->statusFor($userOne, $userTwo) === self::STATUS_WAR;
    }

    /**
     * All user ids the given account is currently at war with.
     *
     * @param int $userId
     * @return array<int, int>
     */
    public function warPartnerIds(int $userId): array
    {
        $now = Date::now();

        $rows = DiplomacyState::query()
            ->where('state', DiplomacyState::STATE_WAR)
            ->where(function ($query) use ($userId): void {
                $query->where('user_a_id', $userId)->orWhere('user_b_id', $userId);
            })
            ->where(function ($query) use ($now): void {
                $query->whereNull('war_expires_at')->orWhere('war_expires_at', '>', $now);
            })
            ->get(['user_a_id', 'user_b_id']);

        $partners = [];
        foreach ($rows as $row) {
            $partners[] = $row->user_a_id === $userId ? $row->user_b_id : $row->user_a_id;
        }

        return $partners;
    }

    /**
     * Union of the war partners of several accounts (fork-original helper,
     * used by the bot alliance invite pass to map a group's enemy set).
     * The input accounts themselves never appear in the result.
     *
     * @param array<int, int> $userIds
     * @return array<int, int>
     */
    public function warPartnersOfUserIds(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $now = Date::now();

        $rows = DiplomacyState::query()
            ->where('state', DiplomacyState::STATE_WAR)
            ->where(function ($query) use ($userIds): void {
                $query->whereIn('user_a_id', $userIds)->orWhereIn('user_b_id', $userIds);
            })
            ->where(function ($query) use ($now): void {
                $query->whereNull('war_expires_at')->orWhere('war_expires_at', '>', $now);
            })
            ->get(['user_a_id', 'user_b_id']);

        $partners = [];
        foreach ($rows as $row) {
            if (in_array($row->user_a_id, $userIds, true)) {
                $partners[] = $row->user_b_id;
            }
            if (in_array($row->user_b_id, $userIds, true)) {
                $partners[] = $row->user_a_id;
            }
        }

        return array_values(array_unique(array_diff($partners, $userIds)));
    }

    /**
     * Whether the account is currently at war with any of the given accounts.
     *
     * @param int $userId
     * @param array<int, int> $otherUserIds
     * @return bool
     */
    public function atWarWithAnyOf(int $userId, array $otherUserIds): bool
    {
        return count(array_intersect($this->warPartnerIds($userId), $otherUserIds)) > 0;
    }

    /**
     * Declare war on another account. Wars are locked for their full duration:
     * re-declaring while at war keeps the original expiry (no extension).
     *
     * @param int $declarerUserId
     * @param int $targetUserId
     * @return DiplomacyState
     * @throws Exception
     */
    public function declareWar(int $declarerUserId, int $targetUserId): DiplomacyState
    {
        if ($declarerUserId === $targetUserId) {
            throw new Exception('Cannot declare war on yourself');
        }

        if ($this->allianceService->arePlayersInSameAlliance($declarerUserId, $targetUserId)) {
            throw new Exception('Cannot declare war on an alliance member');
        }

        [$a, $b] = DiplomacyState::pairOf($declarerUserId, $targetUserId);
        $this->flushExpiredWar($a, $b);

        $row = DiplomacyState::where('user_a_id', $a)->where('user_b_id', $b)->first();

        if ($row !== null && $row->state === DiplomacyState::STATE_WAR) {
            // Already at war — the declaration window is locked, keep original expiry.
            return $row;
        }

        if ($row === null) {
            $row = new DiplomacyState();
            $row->user_a_id = $a;
            $row->user_b_id = $b;
        }

        $warDays = (int) config('bots.war.diplomacy.war_days', 7);

        $row->state = DiplomacyState::STATE_WAR;
        $row->declared_by_user_id = $declarerUserId;
        $row->war_expires_at = Date::now()->addDays($warDays);
        $row->save();

        $this->forgetCache($a, $b);

        // Shout the declaration into the public universe chat (fork-original).
        $declarer = User::find($declarerUserId);
        $target = User::find($targetUserId);
        resolve(ChatService::class)->announceWarDeclaration(
            $declarer !== null ? $declarer->username : 'Someone',
            $target !== null ? $target->username : 'someone'
        );


        return $row;
    }

    /**
     * Reset a pair back to neutral.
     *
     * @internal Not exposed to players — declared wars are locked for their
     *           full duration (user decision 2026-11-29). Only the expiry
     *           scheduler and tests may call this.
     *
     * @param int $userOne
     * @param int $userTwo
     * @return void
     */
    public function setNeutral(int $userOne, int $userTwo): void
    {
        [$a, $b] = DiplomacyState::pairOf($userOne, $userTwo);

        DiplomacyState::where('user_a_id', $a)
            ->where('user_b_id', $b)
            ->update([
                'state' => DiplomacyState::STATE_NEUTRAL,
                'declared_by_user_id' => null,
                'war_expires_at' => null,
            ]);

        $this->forgetCache($a, $b);
    }

    /**
     * Expiry moment of the current war between the pair, or null when not
     * at war.
     *
     * @param int $userOne
     * @param int $userTwo
     * @return Carbon|null
     */
    public function warExpiresAt(int $userOne, int $userTwo): Carbon|null
    {
        [$a, $b] = DiplomacyState::pairOf($userOne, $userTwo);
        $this->flushExpiredWar($a, $b);

        $row = DiplomacyState::where('user_a_id', $a)
            ->where('user_b_id', $b)
            ->where('state', DiplomacyState::STATE_WAR)
            ->first();

        return $row?->war_expires_at;
    }

    /**
     * Reset all expired wars. Called by the scheduler; reads also lazily
     * expire their own pair so hot paths stay correct between scheduler runs.
     *
     * @return int Number of pairs reset to neutral
     */
    public function expireExpiredWars(): int
    {
        $count = DiplomacyState::query()
            ->where('state', DiplomacyState::STATE_WAR)
            ->whereNotNull('war_expires_at')
            ->where('war_expires_at', '<=', Date::now())
            ->update([
                'state' => DiplomacyState::STATE_NEUTRAL,
                'declared_by_user_id' => null,
                'war_expires_at' => null,
            ]);

        $this->stateCache = [];

        return $count;
    }

    /**
     * Raw stored state for the pair (0/1), lazily expiring an overdue war row.
     *
     * @param int $userOne
     * @param int $userTwo
     * @return int
     */
    private function stateFor(int $userOne, int $userTwo): int
    {
        [$a, $b] = DiplomacyState::pairOf($userOne, $userTwo);
        $key = $a . ':' . $b;

        if (isset($this->stateCache[$key])) {
            return $this->stateCache[$key];
        }

        $this->flushExpiredWar($a, $b);

        $state = DiplomacyState::where('user_a_id', $a)
            ->where('user_b_id', $b)
            ->value('state') ?? DiplomacyState::STATE_NEUTRAL;

        $this->stateCache[$key] = (int) $state;

        return (int) $state;
    }

    /**
     * Persist a neutral reset for a single pair whose war timer ran out.
     */
    private function flushExpiredWar(int $a, int $b): void
    {
        $expired = DiplomacyState::query()
            ->where('user_a_id', $a)
            ->where('user_b_id', $b)
            ->where('state', DiplomacyState::STATE_WAR)
            ->whereNotNull('war_expires_at')
            ->where('war_expires_at', '<=', Date::now())
            ->exists();

        if ($expired) {
            $this->setNeutral($a, $b);
        }
    }

    private function forgetCache(int $a, int $b): void
    {
        unset($this->stateCache[$a . ':' . $b]);
    }
}
