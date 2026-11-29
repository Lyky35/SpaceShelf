<?php

namespace OGame\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Diplomatic state between two player accounts (fork-original, best-effort —
 * NOT a documented vanilla OGame mechanic). Rows are stored canonically with
 * user_a_id < user_b_id so each account pair has exactly one row.
 *
 * @property int $id
 * @property int $user_a_id
 * @property int $user_b_id
 * @property int $state
 * @property int|null $declared_by_user_id
 * @property Carbon|null $war_expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'user_a_id',
    'user_b_id',
    'state',
    'declared_by_user_id',
    'war_expires_at',
])]
#[Table(name: 'diplomacy_states')]
class DiplomacyState extends Model
{
    public const STATE_NEUTRAL = 0;
    public const STATE_WAR = 1;

    /**
     * Normalizes an unordered account pair into the canonical (a < b) order.
     *
     * @return array{0: int, 1: int}
     */
    public static function pairOf(int $userOne, int $userTwo): array
    {
        return $userOne < $userTwo ? [$userOne, $userTwo] : [$userTwo, $userOne];
    }

    protected function casts(): array
    {
        return [
            'state' => 'integer',
            'war_expires_at' => 'datetime',
        ];
    }
}
