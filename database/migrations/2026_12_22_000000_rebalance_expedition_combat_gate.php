<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    /**
     * Run the migrations.
     *
     * Expedition combat-gate rebalance (follows the 2026-12-20 peaceful-pool
     * rebalance). The Discoverer enemy-chance halving is removed in code
     * (CharacterClassService::getExpeditionEnemyChanceMultiplier is now a
     * uniform 1.0), so every class rolls the full encounter gate.
     *
     * Final per-expedition chances (all classes):
     *
     * - Combat gate 20% -> 30%: pirates 15% + aliens 15%. The gate decides
     *   WHETHER combat happens; the (now equal) pirates/aliens weights only
     *   split an encounter 50/50 between the two enemy types.
     * - resources 15% -> 6% and ships 10% -> 6% (pinned).
     * - The unchanged events (dark matter, nothing, delay, items, speed-up,
     *   merchant, black hole) scale proportionally by x58/55 so their ratios
     *   are preserved: they gave up mass to the gate (+10) and to
     *   resources/ships (-13), absorbing +3 net (55% -> 58%).
     *
     * The peaceful weights are rescaled so they read directly as the final
     * per-expedition percentages: the pool sums to 70 = the peaceful share of
     * a 30% gate (values rounded to 3 decimals). Final rates: pirates 15,
     * aliens 15, resources 6, ships 6, dark matter 21.589, nothing 22.004,
     * delay 6.601, items 4.857, speed-up 2.42, merchant 0.352, black hole
     * 0.176 — summing to 100%.
     *
     * @return void
     */
    public function up(): void
    {
        $settings = [
            // Combat gate: 30% of expeditions run into pirates or aliens.
            'expedition_combat_encounter_chance' => '30',
            // Equal weights -> a 50/50 split of encounters (15% pirates, 15% aliens).
            'expedition_weight_pirates' => '1.5',
            'expedition_weight_aliens' => '1.5',
            // Peaceful pool (sums to 70 = the peaceful share of a 30% gate),
            // so each weight reads directly as its final per-expedition %.
            'expedition_weight_resources' => '6',
            'expedition_weight_ships' => '6',
            'expedition_weight_dark_matter' => '21.589',
            'expedition_weight_nothing' => '22.004',
            'expedition_weight_delay' => '6.601',
            'expedition_weight_items' => '4.857',
            'expedition_weight_speedup' => '2.42',
            'expedition_weight_merchant' => '0.352',
            'expedition_weight_black_hole' => '0.176',
        ];

        foreach ($settings as $key => $value) {
            DB::table('settings')->updateOrInsert(
                ['key' => $key],
                ['value' => $value, 'updated_at' => now()]
            );
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down(): void
    {
        // Restore the state from before this migration: the 20% gate with the
        // 2026-12-20 peaceful-pool weights and the 3.0/1.5 pirate:alien split.
        $settings = [
            'expedition_combat_encounter_chance' => '20',
            'expedition_weight_pirates' => '3.0',
            'expedition_weight_aliens' => '1.5',
            'expedition_weight_resources' => '15',
            'expedition_weight_ships' => '10',
            'expedition_weight_dark_matter' => '20.472',
            'expedition_weight_nothing' => '20.866',
            'expedition_weight_delay' => '6.26',
            'expedition_weight_items' => '4.606',
            'expedition_weight_speedup' => '2.295',
            'expedition_weight_merchant' => '0.334',
            'expedition_weight_black_hole' => '0.167',
        ];

        foreach ($settings as $key => $value) {
            DB::table('settings')->updateOrInsert(
                ['key' => $key],
                ['value' => $value, 'updated_at' => now()]
            );
        }
    }
};
