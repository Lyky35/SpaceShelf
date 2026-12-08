<?php

namespace OGame\Services;

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use OGame\Enums\AllianceClass;
use OGame\Enums\DarkMatterTransactionType;
use OGame\Factories\PlanetServiceFactory;
use OGame\Factories\PlayerServiceFactory;
use OGame\Models\Alliance;
use OGame\Models\AllianceMember;
use OGame\Models\AllianceRank;
use OGame\Models\Planet;
use OGame\Models\User;

/**
 * Class AllianceClassService.
 *
 * Alliance class selection, paid changes and per-planet class settlement.
 *
 * @package OGame\Services
 */
class AllianceClassService
{
    public const PRICE = 500000;
    public const COOLDOWN = 300;

    public function forUser(User $user): AllianceClass|null
    {
        if (!$user->exists) {
            return null;
        }
        // Long-running schedules and factory-cached Users may already have left
        // the alliance; always read the current relationship from the database.
        $value = DB::table('users')->join('alliances', 'alliances.id', '=', 'users.alliance_id')
            ->where('users.id', $user->id)->value('alliances.alliance_class');
        return $value === null ? null : AllianceClass::tryFrom((int) $value);
    }

    public function is(User $user, AllianceClass $class): bool
    {
        return $this->forUser($user) === $class;
    }

    public function state(User $user): array
    {
        $fresh = $user->fresh();
        if ($fresh === null) {
            abort(404);
        }
        $user = $fresh;
        $alliance = $user->alliance_id !== null ? Alliance::find($user->alliance_id) : null;
        $member = $alliance !== null ? AllianceMember::where('alliance_id', $alliance->id)->where('user_id', $user->id)->first() : null;
        $cooldownUntil = 0;
        if ($alliance?->class_changed_at !== null) {
            $cooldownUntil = (int) $alliance->class_changed_at->timestamp + self::COOLDOWN;
        }
        return [
            'alliance_id' => $alliance?->id,
            'class_id' => $alliance?->alliance_class,
            'revision' => (int) ($alliance->class_revision ?? 0),
            'can_manage' => $member?->hasPermission(AllianceRank::PERMISSION_MANAGE_CLASSES) ?? false,
            'free_at' => $alliance !== null && !$alliance->class_selection_used && $alliance->created_at !== null ? $alliance->created_at->copy()->addDays(14)->timestamp : null,
            'cooldown_until' => $cooldownUntil,
            'price' => self::PRICE,
            'balance' => (int) $user->dark_matter,
            'vacation' => (bool) $user->vacation_mode,
            'items' => DB::table('alliance_class_items')->where('user_id', $user->id)->pluck('quantity', 'class_id')->all(),
            'server_time' => now()->timestamp,
        ];
    }

    /**
     * Settle the old state inside the lock. The caller holds the alliance lock;
     * members are processed in account id then planet id order.
     */
    public function settleMember(int $uid, int $at): void
    {
        $player = app(PlayerServiceFactory::class)->make($uid, true);
        foreach (Planet::where('user_id', $uid)->where('destroyed', 0)->orderBy('id')->pluck('id') as $pid) {
            app(PlanetServiceFactory::class)->makeForPlayer($player, $pid, false)->update($at);
        }
    }

    public function refreshMember(int $uid, AllianceClass|null $class, int $at): void
    {
        $player = app(PlayerServiceFactory::class)->make($uid, true);
        foreach (Planet::where('user_id', $uid)->where('destroyed', 0)->orderBy('id')->pluck('id') as $pid) {
            $planet = app(PlanetServiceFactory::class)->makeForPlayer($player, $pid, false);
            $planet->applyAllianceClass($class, $at);
        }
    }

    public function saveMembership(User $user): void
    {
        DB::transaction(function () use ($user) {
            $ids = array_filter([$user->getOriginal('alliance_id'), $user->alliance_id]);
            $alliances = Alliance::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            $current = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless($current->alliance_id === $user->getOriginal('alliance_id'), 409, __('alliance_class.changed'));
            $hasBonus = $alliances->contains(fn ($alliance) => $alliance->alliance_class !== null);
            Planet::where('user_id', $user->id)->where('destroyed', 0)->orderBy('id')->lockForUpdate()->get(['id']);
            $at = (int) now()->timestamp;
            if ($hasBonus) {
                $this->settleMember($user->id, $at);
            }
            $user->save();
            if ($hasBonus) {
                $targetClass = $alliances->firstWhere('id', $user->alliance_id)?->alliance_class;
                $this->refreshMember($user->id, $targetClass ? AllianceClass::from($targetClass) : null, $at);
            }
        }, 5);
    }

    public function operate(int $uid, array $data): array
    {
        $hash = hash('sha256', json_encode([$data['action'], $data['class_id'], $data['alliance_id'], $data['revision']], JSON_THROW_ON_ERROR));
        return DB::transaction(function () use ($uid, $data, $hash) {
            // The alliance lock precedes account locks; every class selection and
            // membership change follows the same order.
            $alliance = Alliance::whereKey($data['alliance_id'])->lockForUpdate()->first();
            $user = User::whereKey($uid)->lockForUpdate()->firstOrFail();
            $prior = DB::table('alliance_class_operations')->where(['user_id' => $uid, 'request_id' => $data['request_id']])->first();
            if ($prior) {
                abort_unless(hash_equals($prior->payload_hash, $hash), 409, __('alliance_class.changed'));
                return json_decode($prior->result, true, flags: JSON_THROW_ON_ERROR);
            }
            abort_unless($alliance && (int) $user->alliance_id === $alliance->id, 403, __('alliance_class.forbidden'));
            abort_if($user->vacation_mode, 403, __('alliance_class.vacation'));
            $member = AllianceMember::where('alliance_id', $alliance->id)->where('user_id', $uid)->first();
            abort_unless($member?->hasPermission(AllianceRank::PERMISSION_MANAGE_CLASSES) ?? false, 403, __('alliance_class.forbidden'));
            abort_unless((int) $alliance->class_revision === $data['revision'], 409, __('alliance_class.changed'));
            $class = AllianceClass::from($data['class_id']);
            $action = $data['action'];
            $oldClass = $alliance->alliance_class;
            $cost = 0;
            $transactionId = null;
            $members = collect();
            if ($action !== 'buy') {
                abort_if((int) $oldClass === $class->value, 409, __('alliance_class.already_active'));
                abort_if($alliance->class_changed_at && now()->timestamp < (int) $alliance->class_changed_at->timestamp + self::COOLDOWN, 409, __('alliance_class.cooldown'));
                if ($action === 'free') {
                    abort_if($alliance->class_selection_used || $alliance->created_at === null || now()->lt($alliance->created_at->copy()->addDays(14)), 409, __('alliance_class.not_free'));
                }
                $members = User::where('alliance_id', $alliance->id)->orderBy('id')->lockForUpdate()->pluck('id');
                // The effective moment is fixed once all planets are locked; the
                // per-planet settlement must not re-read the current time.
                Planet::whereIn('user_id', $members)->where('destroyed', 0)->orderBy('id')->lockForUpdate()->get(['id']);
                $at = (int) now()->timestamp;
                foreach ($members as $memberId) {
                    $this->settleMember($memberId, $at);
                }
            }
            if (in_array($action, ['buy', 'buy_use'], true)) {
                $cost = self::PRICE;
                abort_if($user->dark_matter < $cost, 422, __('alliance_class.insufficient'));
                $transactionId = app(DarkMatterService::class)->debit($user, $cost, DarkMatterTransactionType::ALLIANCE_CLASS->value, $class->label());
            }
            $holding = ['user_id' => $uid, 'class_id' => $class->value];
            if ($action === 'buy') {
                DB::table('alliance_class_items')->insertOrIgnore($holding + ['quantity' => 0]);
                DB::table('alliance_class_items')->where($holding)->increment('quantity');
            } elseif ($action === 'use') {
                abort_unless(DB::table('alliance_class_items')->where($holding)->where('quantity', '>', 0)->decrement('quantity') === 1, 409, __('alliance_class.no_item'));
            }
            if ($action !== 'buy') {
                $alliance->alliance_class = $class->value;
                $alliance->class_selection_used = true;
                $alliance->class_changed_at = Date::createFromTimestamp($at);
                $alliance->class_revision++;
                $alliance->save();
                foreach ($members as $memberId) {
                    $this->refreshMember($memberId, $class, $at);
                }
            }
            $result = ['success' => true, 'class_id' => $alliance->alliance_class, 'revision' => (int) $alliance->class_revision, 'cost' => $cost];
            DB::table('alliance_class_operations')->insert([
                'user_id' => $uid, 'alliance_id' => $alliance->id, 'request_id' => $data['request_id'],
                'action' => $action, 'payload_hash' => $hash, 'old_class' => $oldClass,
                'new_class' => $class->value, 'cost' => $cost, 'dark_matter_transaction_id' => $transactionId,
                'result' => json_encode($result, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
            return $result;
        }, 5);
    }
}
