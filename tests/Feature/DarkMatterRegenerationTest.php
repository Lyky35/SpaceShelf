<?php

namespace Tests\Feature;

use OGame\Models\DarkMatterTransaction;
use OGame\Models\User;
use OGame\Services\DarkMatterService;
use OGame\Services\SettingsService;
use Tests\IsolatedAccountTestCase;

/**
 * Covers the passive Dark Matter regeneration faucet (DarkMatterService::processRegeneration).
 *
 * The scheduler runs the regeneration command every five minutes; these tests
 * pin the grant semantics: one configured amount per elapsed period, catch-up
 * for whole periods missed while the scheduler was away, and whole-period
 * timestamp alignment so the faucet neither drifts nor double-grants.
 */
class DarkMatterRegenerationTest extends IsolatedAccountTestCase
{
    private DarkMatterService $darkMatterService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->darkMatterService = resolve(DarkMatterService::class);
    }

    /**
     * Configure the regeneration knobs for the service under test.
     */
    private function configureRegeneration(bool $enabled, int $periodSeconds, int $amount): void
    {
        $settings = resolve(SettingsService::class);
        $settings->set('dark_matter_regen_enabled', $enabled ? 1 : 0);
        $settings->set('dark_matter_regen_period', $periodSeconds);
        $settings->set('dark_matter_regen_amount', $amount);
    }

    /**
     * Count regeneration transactions for the test user.
     */
    private function regenerationTransactionCount(int $userId): int
    {
        return DarkMatterTransaction::where('user_id', $userId)
            ->where('type', 'regeneration')
            ->count();
    }

    public function testRegenerationGrantsOneAmountPerElapsedPeriod(): void
    {
        $this->configureRegeneration(true, 3600, 100);

        $user = User::findOrFail($this->currentUserId);
        $balanceBefore = (int)$user->dark_matter;
        $lastRegenBefore = now()->subSeconds(3600);
        $user->dark_matter_last_regen = $lastRegenBefore;
        $user->save();

        $this->darkMatterService->processRegeneration($user);

        $user->refresh();
        $this->assertSame($balanceBefore + 100, (int)$user->dark_matter);
        // The timestamp advances by exactly one period: aligned, not reset to now().
        $this->assertSame(
            $lastRegenBefore->getTimestamp() + 3600,
            $user->dark_matter_last_regen?->getTimestamp()
        );
        $this->assertSame(1, $this->regenerationTransactionCount($user->id));
    }

    public function testRegenerationCatchesUpMissedPeriods(): void
    {
        $this->configureRegeneration(true, 3600, 100);

        $user = User::findOrFail($this->currentUserId);
        $balanceBefore = (int)$user->dark_matter;
        // Three and a half hours since the last regeneration: three whole
        // periods elapsed, the half period stays unclaimed.
        $lastRegenBefore = now()->subSeconds(12600);
        $user->dark_matter_last_regen = $lastRegenBefore;
        $user->save();

        $this->darkMatterService->processRegeneration($user);

        $user->refresh();
        $this->assertSame($balanceBefore + 300, (int)$user->dark_matter);
        $this->assertSame(
            $lastRegenBefore->getTimestamp() + 10800,
            $user->dark_matter_last_regen?->getTimestamp()
        );

        $transaction = DarkMatterTransaction::where('user_id', $user->id)
            ->where('type', 'regeneration')
            ->latest('id')
            ->first();
        $this->assertNotNull($transaction);
        $this->assertSame(300, (int)$transaction->amount);
    }

    public function testRegenerationDoesNotGrantBeforePeriodElapses(): void
    {
        $this->configureRegeneration(true, 3600, 100);

        $user = User::findOrFail($this->currentUserId);
        $balanceBefore = (int)$user->dark_matter;
        $user->dark_matter_last_regen = now()->subSeconds(3599);
        $user->save();

        $this->darkMatterService->processRegeneration($user);

        $user->refresh();
        $this->assertSame($balanceBefore, (int)$user->dark_matter);
        $this->assertSame(0, $this->regenerationTransactionCount($user->id));
    }

    public function testRegenerationIsSkippedWhenDisabled(): void
    {
        $this->configureRegeneration(false, 3600, 100);

        $user = User::findOrFail($this->currentUserId);
        $balanceBefore = (int)$user->dark_matter;
        $user->dark_matter_last_regen = now()->subSeconds(7200);
        $user->save();

        $this->darkMatterService->processRegeneration($user);

        $user->refresh();
        $this->assertSame($balanceBefore, (int)$user->dark_matter);
        $this->assertSame(0, $this->regenerationTransactionCount($user->id));
    }

    public function testFirstRegenerationGrantsImmediately(): void
    {
        $this->configureRegeneration(true, 3600, 100);

        $user = User::findOrFail($this->currentUserId);
        $balanceBefore = (int)$user->dark_matter;
        // Users without a regeneration history are seeded on their first pass.
        $user->dark_matter_last_regen = null;
        $user->save();

        $this->darkMatterService->processRegeneration($user);

        $user->refresh();
        $this->assertSame($balanceBefore + 100, (int)$user->dark_matter);
        $this->assertNotNull($user->dark_matter_last_regen);
        $this->assertSame(1, $this->regenerationTransactionCount($user->id));
    }
}
