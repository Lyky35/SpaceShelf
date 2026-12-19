<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    /**
     * Run the migrations.
     *
     * Enables passive Dark Matter regeneration for every player: 100 Dark
     * Matter per hour. The scheduler runs the regeneration command every
     * five minutes, and DarkMatterService::processRegeneration catches up
     * whole elapsed periods, so the faucet stays exact even after scheduler
     * downtime. The three settings remain tunable from the admin server
     * settings page.
     *
     * @return void
     */
    public function up(): void
    {
        $settings = [
            'dark_matter_regen_enabled' => '1',
            'dark_matter_regen_period' => '3600',
            'dark_matter_regen_amount' => '100',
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
        $settings = [
            'dark_matter_regen_enabled' => '0',
            'dark_matter_regen_period' => '604800',
            'dark_matter_regen_amount' => '150000',
        ];

        foreach ($settings as $key => $value) {
            DB::table('settings')->updateOrInsert(
                ['key' => $key],
                ['value' => $value, 'updated_at' => now()]
            );
        }
    }
};
