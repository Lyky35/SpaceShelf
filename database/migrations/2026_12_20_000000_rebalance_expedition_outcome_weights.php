<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    /**
     * Run the migrations.
     *
     * Expedition peaceful-pool rebalance. The combat encounter gate (20%,
     * Discoverer 10%) is unchanged; the peaceful weights are rescaled so
     * they read directly as the normal class's final per-expedition
     * percentages (the pool sums to 80 = the peaceful share of a normal
     * expedition):
     *
     * - resources 29.21% -> 15% base; the freed ~14.21 points go to dark
     *   matter (6.26% -> 20.47%).
     * - ships 14.19% -> 10%; the freed ~4.19 points go to items
     *   (0.42% -> 4.61%).
     * - everything else keeps its exact final rate (nothing 20.87%, delay
     *   6.26%, speedup 2.30%, merchant 0.33%, black hole 0.17%) — their
     *   weights shift only because the pool total changed.
     *
     * Discoverers keep their ×1.125 peaceful scaling (90% peaceful share),
     * and the pirates/aliens weights are untouched — they only split an
     * encounter between the two enemy types.
     *
     * @return void
     */
    public function up(): void
    {
        $weights = [
            'expedition_weight_resources' => '15',
            'expedition_weight_dark_matter' => '20.472',
            'expedition_weight_ships' => '10',
            'expedition_weight_items' => '4.606',
            'expedition_weight_nothing' => '20.866',
            'expedition_weight_delay' => '6.26',
            'expedition_weight_speedup' => '2.295',
            'expedition_weight_merchant' => '0.334',
            'expedition_weight_black_hole' => '0.167',
        ];

        foreach ($weights as $key => $value) {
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
        $weights = [
            'expedition_weight_resources' => '35',
            'expedition_weight_dark_matter' => '7.5',
            'expedition_weight_ships' => '17',
            'expedition_weight_items' => '0.5',
            'expedition_weight_nothing' => '25',
            'expedition_weight_delay' => '7.5',
            'expedition_weight_speedup' => '2.75',
            'expedition_weight_merchant' => '0.4',
            'expedition_weight_black_hole' => '0.2',
        ];

        foreach ($weights as $key => $value) {
            DB::table('settings')->updateOrInsert(
                ['key' => $key],
                ['value' => $value, 'updated_at' => now()]
            );
        }
    }
};
