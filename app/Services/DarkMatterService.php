<?php

namespace OGame\Services;

use Exception;
use Illuminate\Support\Facades\DB;
use OGame\Enums\DarkMatterTransactionType;
use OGame\Models\User;

/**
 * Class DarkMatterService.
 *
 * Primary service for all Dark Matter operations.
 *
 * @package OGame\Services
 */
class DarkMatterService
{
    /**
     * DarkMatterService constructor.
     *
     * @param DarkMatterTransactionService $transactionService
     * @param SettingsService $settingsService
     */
    public function __construct(
        private DarkMatterTransactionService $transactionService,
        private SettingsService $settingsService
    ) {
    }

    /**
     * Credit Dark Matter to a user.
     *
     * @param User $user
     * @param int $amount
     * @param string $type Transaction type from DarkMatterTransactionType enum
     * @param string $description
     * @return void
     * @throws Exception
     */
    public function credit(User $user, int $amount, string $type, string $description): void
    {
        if ($amount < 0) {
            throw new Exception('Cannot credit negative amount');
        }

        DB::transaction(function () use ($user, $amount, $type, $description) {
            // Lock the user row for update
            $user = User::where('id', $user->id)->lockForUpdate()->first();
            if ($user === null) {
                throw new Exception('User not found.');
            }

            // Update balance
            $user->dark_matter += $amount;
            $user->save();

            // Record transaction
            $this->transactionService->recordTransaction(
                $user,
                $amount,
                $type,
                $description,
                $user->dark_matter
            );
        });
    }

    /**
     * Debit Dark Matter from a user.
     *
     * @param User $user
     * @param int $amount
     * @param string $type Transaction type from DarkMatterTransactionType enum
     * @param string $description
     * @return int The id of the recorded dark matter transaction.
     * @throws Exception
     */
    public function debit(User $user, int $amount, string $type, string $description): int
    {
        if ($amount < 0) {
            throw new Exception('Cannot debit negative amount');
        }

        return DB::transaction(function () use ($user, $amount, $type, $description) {
            // Lock the user row for update
            $user = User::where('id', $user->id)->lockForUpdate()->first();
            if ($user === null) {
                throw new Exception('User not found.');
            }

            // Check balance
            if ($user->dark_matter < $amount) {
                throw new Exception("Insufficient Dark Matter. Required: {$amount}, Available: {$user->dark_matter}");
            }

            // Update balance
            $user->dark_matter -= $amount;
            $user->save();

            // Record transaction (negative amount for debit)
            return (int) $this->transactionService->recordTransaction(
                $user,
                -$amount,
                $type,
                $description,
                $user->dark_matter
            )->id;
        });
    }

    /**
     * Get current Dark Matter balance for a user.
     *
     * @param User $user
     * @return int
     */
    public function getBalance(User $user): int
    {
        return $user->dark_matter;
    }

    /**
     * Check if user can afford an amount.
     *
     * @param User $user
     * @param int $amount
     * @return bool
     */
    public function canAfford(User $user, int $amount): bool
    {
        return $user->dark_matter >= $amount;
    }

    /**
     * Process periodic regeneration for a user.
     *
     * Grants one regeneration amount per elapsed period. When multiple
     * periods have passed (e.g. the scheduler missed runs), the elapsed
     * periods are caught up in a single grant, and the last-regen
     * timestamp is advanced by whole periods so the schedule stays aligned
     * instead of drifting with every scheduler pass.
     *
     * @param User $user
     * @return void
     */
    public function processRegeneration(User $user): void
    {
        // Check if regeneration is enabled
        $regenEnabled = (bool)$this->settingsService->get('dark_matter_regen_enabled', 0);
        if (!$regenEnabled) {
            return;
        }

        // Guard against a zero period in a misconfigured server: it would
        // make the elapsed-period division below blow up.
        $regenPeriod = max(1, (int)$this->settingsService->get('dark_matter_regen_period', 604800));
        $regenAmount = (int)$this->settingsService->get('dark_matter_regen_amount', 150000);

        DB::transaction(function () use ($user, $regenPeriod, $regenAmount) {
            // Lock the user row for update
            $user = User::where('id', $user->id)->lockForUpdate()->first();
            if ($user === null) {
                throw new Exception('User not found.');
            }

            // Check if regeneration is due
            if ($user->dark_matter_last_regen === null) {
                // First time regeneration
                $user->dark_matter += $regenAmount;
                $user->dark_matter_last_regen = now();
                $user->save();

                // Record transaction
                $this->transactionService->recordTransaction(
                    $user,
                    $regenAmount,
                    DarkMatterTransactionType::REGENERATION->value,
                    'Periodic Dark Matter regeneration',
                    $user->dark_matter
                );
                return;
            }

            $timeSinceLastRegen = $user->dark_matter_last_regen->diffInSeconds(now());
            // diffInSeconds returns a float; whole elapsed periods are what count.
            $periodsElapsed = intdiv((int)$timeSinceLastRegen, $regenPeriod);

            if ($periodsElapsed >= 1) {
                $totalAmount = $regenAmount * $periodsElapsed;
                $user->dark_matter += $totalAmount;
                // Advance by whole periods so the schedule stays aligned; a
                // late scheduler pass catches up instead of drifting.
                $user->dark_matter_last_regen = $user->dark_matter_last_regen
                    ->copy()
                    ->addSeconds($regenPeriod * $periodsElapsed);
                $user->save();

                // Record transaction
                $this->transactionService->recordTransaction(
                    $user,
                    $totalAmount,
                    DarkMatterTransactionType::REGENERATION->value,
                    $periodsElapsed > 1
                        ? "Periodic Dark Matter regeneration ({$periodsElapsed} periods)"
                        : 'Periodic Dark Matter regeneration',
                    $user->dark_matter
                );
            }
        });
    }

    /**
     * Process regeneration for all eligible users.
     *
     * @return void
     */
    public function processAllRegeneration(): void
    {
        // Check if regeneration is enabled
        $regenEnabled = (bool)$this->settingsService->get('dark_matter_regen_enabled', 0);
        if (!$regenEnabled) {
            return;
        }

        $regenPeriod = (int)$this->settingsService->get('dark_matter_regen_period', 604800);

        // Get users who need regeneration. Chunked by id so the whole universe
        // is never materialized; paging by id (not the mutated regen column)
        // keeps users from reappearing in later chunks.
        User::where(function ($query) use ($regenPeriod) {
            $query->whereNull('dark_matter_last_regen')
                ->orWhere('dark_matter_last_regen', '<=', now()->subSeconds($regenPeriod));
        })->chunkById(100, function ($users) {
            foreach ($users as $user) {
                try {
                    $this->processRegeneration($user);
                } catch (Exception $e) {
                    // Log error but continue processing other users
                    logger()->error("Failed to process regeneration for user {$user->id}: {$e->getMessage()}");
                }
            }
        });
    }

    /**
     * Calculate expedition reward amount.
     *
     * @param bool $hasPathfinder Whether the expedition fleet has Pathfinder ships
     * @param int $astroLevel Player's astrophysics research level; each level boosts the find by 25%
     * @return int
     */
    public function calculateExpeditionReward(bool $hasPathfinder, int $astroLevel = 0): int
    {
        $multiplier = (float)$this->settingsService->get('expedition_dark_matter_multiplier', '1.0');

        if ($hasPathfinder) {
            $min = (int)$this->settingsService->get('expedition_dark_matter_min_pathfinder', 2400);
            $max = (int)$this->settingsService->get('expedition_dark_matter_max_pathfinder', 6400);
        } else {
            $min = (int)$this->settingsService->get('expedition_dark_matter_min_no_pathfinder', 1200);
            $max = (int)$this->settingsService->get('expedition_dark_matter_max_no_pathfinder', 3200);
        }

        $baseReward = rand($min, $max);

        // Astrophysics research boosts dark matter finds by 25% of the base per research level.
        $astroMultiplier = 1 + (0.25 * max(0, $astroLevel));

        return (int)($baseReward * $multiplier * $astroMultiplier);
    }

    /**
     * Calculate speed-up cost based on remaining time.
     * Formula: ceil((remaining_time_in_hours / 2) * (1 / universe_speed))
     * Minimum cost: 1 DM
     *
     * @param int $remainingSeconds
     * @param float $universeSpeed
     * @return int
     */
    public function calculateSpeedupCost(int $remainingSeconds, float $universeSpeed): int
    {
        $remainingHours = $remainingSeconds / 3600;
        $cost = ceil(($remainingHours / 2) * (1 / $universeSpeed));

        return max(1, (int)$cost);
    }
}
