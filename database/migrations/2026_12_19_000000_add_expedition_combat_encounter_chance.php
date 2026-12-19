<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    /**
     * Run the migrations.
     *
     * Sets the expedition combat encounter gate: 20% of expeditions run into
     * pirates or aliens (Discoverer class halves this to 10% through its
     * enemy chance multiplier). The expedition_weight_pirates and
     * expedition_weight_aliens settings keep their values but now only split
     * an encounter between the two enemy types.
     *
     * @return void
     */
    public function up(): void
    {
        DB::table('settings')->updateOrInsert(
            ['key' => 'expedition_combat_encounter_chance'],
            ['value' => '20', 'updated_at' => now()]
        );
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down(): void
    {
        DB::table('settings')->where('key', 'expedition_combat_encounter_chance')->delete();
    }
};
