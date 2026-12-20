<?php

use Illuminate\Database\Migrations\Migration;
use OGame\Models\Bot;

return new class () extends Migration {
    /**
     * Run the migrations.
     *
     * Doubles the stored defense_bias of every existing collector bot so
     * the profile change in config/bots.php (0.9 → 1.8) applies to bots
     * that were created before it: their flat defense floor and the
     * score-scaled bar both ride this bias, and the dynamic strength
     * factor keeps scaling on top. General and discoverer bots are left
     * alone — only the collector profile is the bunker identity.
     *
     * @return void
     */
    public function up(): void
    {
        foreach (Bot::where('profile', 'collector')->get() as $bot) {
            $personality = $bot->personality;
            if (!isset($personality['defense_bias'])) {
                continue;
            }

            $personality['defense_bias'] = round(((float) $personality['defense_bias']) * 2.0, 3);
            $bot->personality = $personality;
            $bot->save();
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down(): void
    {
        foreach (Bot::where('profile', 'collector')->get() as $bot) {
            $personality = $bot->personality;
            if (!isset($personality['defense_bias'])) {
                continue;
            }

            $personality['defense_bias'] = round(((float) $personality['defense_bias']) / 2.0, 3);
            $bot->personality = $personality;
            $bot->save();
        }
    }
};
