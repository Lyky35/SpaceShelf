<?php

namespace OGame\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 *
 *
 * @property int $id
 * @property int $alliance_id
 * @property int $user_id
 * @property int $invited_by_user_id
 * @property int $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Alliance $alliance
 * @property-read User $user
 * @property-read User $invitedBy
 * @method static Builder|AllianceInvitation newModelQuery()
 * @method static Builder|AllianceInvitation newQuery()
 * @method static Builder|AllianceInvitation query()
 * @method static Builder|AllianceInvitation whereId($value)
 * @method static Builder|AllianceInvitation whereAllianceId($value)
 * @method static Builder|AllianceInvitation whereUserId($value)
 * @method static Builder|AllianceInvitation whereInvitedByUserId($value)
 * @method static Builder|AllianceInvitation whereStatus($value)
 * @method static Builder|AllianceInvitation whereCreatedAt($value)
 * @method static Builder|AllianceInvitation whereUpdatedAt($value)
 * @mixin \Eloquent
 */
#[Fillable([
    'alliance_id',
    'user_id',
    'invited_by_user_id',
    'status',
])]
class AllianceInvitation extends Model
{
    use HasFactory;

    /**
     * Status constants
     */
    public const STATUS_PENDING = 0;
    public const STATUS_ACCEPTED = 1;
    public const STATUS_DECLINED = 2;

    /**
     * Get the alliance that extended this invitation.
     */
    public function alliance(): BelongsTo
    {
        return $this->belongsTo(Alliance::class);
    }

    /**
     * Get the invited user.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the alliance member who sent this invitation.
     */
    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_user_id');
    }

    /**
     * Check if the invitation is pending.
     */
    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /**
     * Mark the invitation as accepted.
     */
    public function accept(): void
    {
        $this->status = self::STATUS_ACCEPTED;
    }

    /**
     * Mark the invitation as declined.
     */
    public function decline(): void
    {
        $this->status = self::STATUS_DECLINED;
    }
}
