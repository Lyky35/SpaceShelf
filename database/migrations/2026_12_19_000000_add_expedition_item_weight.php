<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    /**
     * Run the migrations.
     *
     * Give the expedition items outcome a small weight. It was 0 from birth
     * because granting items was a TODO (and the outcome was missing from
     * the weight list and the outcome-to-enum mapping entirely); the
     * shop/auction item catalog is implemented now, and the outcome grants
     * one catalog item per find with the auction's tier split (70/25/5).
     * 0.5 is on par with the merchant outcome (0.4) — the rarest meaningful
     * find.
     *
     * The item_movements ledger requires a movement kind per grant source
     * (CHECK constraint), so add 'loot' for expedition finds alongside
     * award/use/import.
     */
    public function up(): void
    {
        DB::table('settings')->where('key', 'expedition_weight_items')->update([
            'value' => '0.5',
            'updated_at' => now(),
        ]);

        $this->replaceCheck(withLoot: true);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('settings')->where('key', 'expedition_weight_items')->update([
            'value' => '0',
            'updated_at' => now(),
        ]);

        $this->replaceCheck(withLoot: false);
    }

    /**
     * Redefine the item_movements kind CHECK constraint, following the
     * pattern the import/export migration used when it added 'import'.
     */
    private function replaceCheck(bool $withLoot): void
    {
        $connection = DB::connection();
        if (!in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        $drop = $connection instanceof MySqlConnection && $connection->isMaria() ? 'DROP CONSTRAINT' : 'DROP CHECK';
        $loot = $withLoot
            ? "OR (kind = 'loot' AND quantity_delta = 1 AND round_id IS NULL AND request_id IS NULL) "
            : '';
        $condition = "((kind = 'award' AND quantity_delta = 1 AND round_id IS NOT NULL AND request_id IS NULL)
                  OR (kind = 'use' AND quantity_delta = -1 AND round_id IS NULL AND request_id IS NOT NULL)
                  $loot
                  ) AND import_offer_id IS NULL
                  OR (kind = 'import' AND quantity_delta = 1 AND import_offer_id IS NOT NULL AND round_id IS NULL AND request_id IS NULL)";
        DB::statement("ALTER TABLE item_movements $drop item_movement_kind, ADD CONSTRAINT item_movement_kind CHECK ($condition)");
    }
};
