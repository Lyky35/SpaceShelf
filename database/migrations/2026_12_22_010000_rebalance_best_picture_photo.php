<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Run the migrations.
     *
     * Two linked rebalances of the expedition super-nova photo — the
     * ExpeditionFailed variation 9 "Best Picture Of The Universe" entry:
     *
     * 1. The photo result becomes rarer and the freed weight goes to the
     *    items outcome: expedition_weight_nothing 22.004 -> 16.503 and
     *    expedition_weight_items 4.857 -> 10.358 (the peaceful pool still
     *    sums to 70, so each weight reads as its final per-expedition %).
     *    The photo shout rate drops from ~1.47% (22.004 / 15 uniform
     *    variations) to ~1.10% per expedition, while item finds more than
     *    double to 10.358%.
     *
     * 2. Photo entries feed a daily contest (fork-original): every
     *    variation-9 result now records an entry in
     *    expedition_best_picture_entries. The
     *    spaceshelf:scheduler:award-best-picture-winner draw picks one
     *    undrawn entry per day, grants a random catalog item (logged as the
     *    new 'contest' movement kind, following the auction's 70/25/5 tier
     *    split) and announces the winner in the public chat.
     */
    public function up(): void
    {
        $settings = [
            // Peaceful pool (still sums to 70): the super-nova photo outcome
            // gives up 5.501 points of weight to the items outcome.
            'expedition_weight_nothing' => '16.503',
            'expedition_weight_items' => '10.358',
        ];

        foreach ($settings as $key => $value) {
            DB::table('settings')->updateOrInsert(
                ['key' => $key],
                ['value' => $value, 'updated_at' => now()]
            );
        }

        // One row per super-nova photo captured; the daily draw consumes one
        // undrawn row per run (drawn_at marks the consumed entry). users.id is
        // an unsigned int, so follow the player_items/alliance-class FK pattern.
        Schema::create('expedition_best_picture_entries', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('user_id');
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->timestamp('captured_at');
            $t->timestamp('drawn_at')->nullable();
            $t->index(['drawn_at', 'captured_at']);
        });

        // The contest prize is a new grant source for the item_movements
        // ledger, so teach the kind CHECK constraint about it.
        $this->replaceCheck(withContest: true);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $settings = [
            // Restore the pre-rebalance weights from 2026_12_22_000000.
            'expedition_weight_nothing' => '22.004',
            'expedition_weight_items' => '4.857',
        ];

        foreach ($settings as $key => $value) {
            DB::table('settings')->updateOrInsert(
                ['key' => $key],
                ['value' => $value, 'updated_at' => now()]
            );
        }

        Schema::dropIfExists('expedition_best_picture_entries');

        $this->replaceCheck(withContest: false);
    }

    /**
     * Redefine the item_movements kind CHECK constraint, following the
     * pattern the expedition item weight migration used when it added 'loot'.
     */
    private function replaceCheck(bool $withContest): void
    {
        $connection = DB::connection();
        if (!in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        $drop = $connection instanceof MySqlConnection && $connection->isMaria() ? 'DROP CONSTRAINT' : 'DROP CHECK';
        $contest = $withContest
            ? "OR (kind = 'contest' AND quantity_delta = 1 AND round_id IS NULL AND request_id IS NULL) "
            : '';
        $condition = "((kind = 'award' AND quantity_delta = 1 AND round_id IS NOT NULL AND request_id IS NULL)
                  OR (kind = 'use' AND quantity_delta = -1 AND round_id IS NULL AND request_id IS NOT NULL)
                  OR (kind = 'loot' AND quantity_delta = 1 AND round_id IS NULL AND request_id IS NULL)
                  $contest
                  ) AND import_offer_id IS NULL
                  OR (kind = 'import' AND quantity_delta = 1 AND import_offer_id IS NOT NULL AND round_id IS NULL AND request_id IS NULL)";
        DB::statement("ALTER TABLE item_movements $drop item_movement_kind, ADD CONSTRAINT item_movement_kind CHECK ($condition)");
    }
};
