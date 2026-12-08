<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('import_export_offers', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('user_id')->nullable();
            $t->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $t->date('offer_date');
            $t->unique(['user_id', 'offer_date']);
            $t->unsignedBigInteger('expires_at');
            $t->unsignedSmallInteger('rules_version')->default(1);
            $t->unsignedSmallInteger('item_version')->default(1);
            $t->string('tier', 10);
            $t->unsignedInteger('price_points');
            $t->unsignedInteger('reroll_dm');
            $t->string('status', 12)->default('offered');
            $t->unsignedTinyInteger('revision')->default(0);
            $t->unsignedTinyInteger('rerolls_used')->default(0);
            $t->string('current_item_key', 40)->nullable();
            $t->unsignedBigInteger('opened_at')->nullable();
            $t->unsignedBigInteger('claimed_at')->nullable();
            $t->index(['status', 'expires_at', 'id']);
        });
        Schema::create('import_export_actions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('offer_id')->constrained('import_export_offers');
            $t->unsignedTinyInteger('revision_after');
            $t->unique(['offer_id', 'revision_after']);
            $t->string('action', 12);
            $t->unsignedInteger('user_id')->nullable();
            $t->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $t->uuid('request_id')->nullable();
            $t->unique(['user_id', 'request_id']);
            $t->char('payload_hash', 64)->nullable();
            $t->unsignedInteger('honor_spent')->default(0);
            $t->unsignedBigInteger('paid_half_points')->default(0);
            $t->unsignedInteger('dm_spent')->default(0);
            $t->foreignId('dm_transaction_id')->nullable()->unique()->constrained('dark_matter_transactions')->nullOnDelete();
            $t->string('item_before', 40)->nullable();
            $t->string('item_after', 40);
            $t->json('result');
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('import_export_payment_sources', function (Blueprint $t) {
            $t->foreignId('action_id')->constrained('import_export_actions');
            $t->unsignedInteger('source_planet_id');
            foreach (['metal', 'crystal', 'deuterium'] as $resource) {
                $t->unsignedBigInteger($resource);
            }
            $t->primary(['action_id', 'source_planet_id']);
        });
        Schema::table('item_movements', function (Blueprint $t) {
            $t->foreignId('import_offer_id')->nullable()->unique()->constrained('import_export_offers');
        });
        $this->replaceCheck(true);
    }

    public function down(): void
    {
        if (DB::table('import_export_actions')->exists()) {
            throw new RuntimeException('已有进出口交易，须保留流水及持仓。');
        }
        $this->replaceCheck(false);
        Schema::table('item_movements', function (Blueprint $t) {
            $t->dropForeign(['import_offer_id']);
            $t->dropUnique(['import_offer_id']);
            $t->dropColumn('import_offer_id');
        });
        Schema::dropIfExists('import_export_payment_sources');
        Schema::dropIfExists('import_export_actions');
        Schema::dropIfExists('import_export_offers');
    }

    private function replaceCheck(bool $withImports): void
    {
        $connection = DB::connection();
        if (!in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        $drop = $connection instanceof MySqlConnection && $connection->isMaria() ? 'DROP CONSTRAINT' : 'DROP CHECK';
        $existing = "(kind = 'award' AND quantity_delta = 1 AND round_id IS NOT NULL AND request_id IS NULL)
                  OR (kind = 'use' AND quantity_delta = -1 AND round_id IS NULL AND request_id IS NOT NULL)";
        $condition = $withImports
            ? "(($existing) AND import_offer_id IS NULL) OR (kind = 'import' AND quantity_delta = 1
                AND import_offer_id IS NOT NULL AND round_id IS NULL AND request_id IS NULL)"
            : $existing;
        DB::statement("ALTER TABLE item_movements $drop item_movement_kind, ADD CONSTRAINT item_movement_kind CHECK ($condition)");
    }
};
