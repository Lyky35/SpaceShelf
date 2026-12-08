<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->boolean('auctioneer_notifications')->default(true);
        });
        Schema::table('planets', fn (Blueprint $t) => $t->boolean('has_item_effects')->default(false));
        Schema::create('auction_rounds', function (Blueprint $t) {
            $t->id();
            $t->date('slot_date');
            $t->unsignedTinyInteger('slot_hour');
            $t->unique(['slot_date', 'slot_hour']);
            $t->unsignedBigInteger('starts_at');
            $t->unsignedBigInteger('ends_at');
            $t->unsignedBigInteger('settled_at')->nullable();
            $t->string('status', 20)->default('open');
            $t->string('item_key', 40);
            $t->unsignedSmallInteger('item_version')->default(1);
            $t->string('tier', 10);
            $t->unsignedInteger('opening_points');
            $t->unsignedInteger('min_increment')->default(1000);
            $t->unsignedBigInteger('highest_points')->default(0);
            $t->unsignedInteger('bid_count')->default(0);
            $t->index(['status', 'ends_at']);
            $t->index(['status', 'starts_at']);
        });
        Schema::create('auction_bids', function (Blueprint $t) {
            $t->id();
            $t->foreignId('round_id')->constrained('auction_rounds');
            $t->unsignedInteger('seq');
            $t->unsignedInteger('user_id')->nullable();
            $t->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $t->uuid('request_id');
            $t->char('payload_hash', 64);
            $t->unsignedBigInteger('delta_points');
            $t->unsignedBigInteger('personal_total_after');
            $t->unsignedBigInteger('accepted_at');
            $t->unique(['round_id', 'seq']);
            $t->unique(['user_id', 'request_id']);
            $t->index(['round_id', 'user_id', 'seq']);
        });
        Schema::create('auction_bid_sources', function (Blueprint $t) {
            $t->foreignId('bid_id')->constrained('auction_bids');
            $t->unsignedInteger('source_planet_id');
            foreach (['metal', 'crystal', 'deuterium'] as $resource) {
                $t->unsignedBigInteger($resource);
            }
            $t->primary(['bid_id', 'source_planet_id']);
        });
        Schema::create('player_items', function (Blueprint $t) {
            $t->unsignedInteger('user_id');
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->string('item_key', 40);
            $t->unsignedSmallInteger('item_version');
            $t->unsignedInteger('quantity')->default(0);
            $t->primary(['user_id', 'item_key', 'item_version']);
        });
        Schema::create('item_movements', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('user_id')->nullable();
            $t->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $t->string('item_key', 40);
            $t->unsignedSmallInteger('item_version');
            $t->string('kind', 8);
            $t->tinyInteger('quantity_delta');
            $t->foreignId('round_id')->nullable()->unique()->constrained('auction_rounds');
            $t->uuid('request_id')->nullable();
            $t->char('payload_hash', 64)->nullable();
            $t->unsignedInteger('target_planet_id')->nullable();
            $t->json('result')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['user_id', 'request_id']);
            $t->index(['user_id', 'item_key', 'item_version', 'id']);
        });
        Schema::create('planet_item_effects', function (Blueprint $t) {
            $t->unsignedInteger('planet_id');
            $t->foreign('planet_id')->references('id')->on('planets')->cascadeOnDelete();
            $t->string('resource_type', 12);
            $t->string('item_key', 40);
            $t->unsignedSmallInteger('item_version');
            $t->unsignedTinyInteger('bonus_percent');
            $t->unsignedBigInteger('starts_at');
            $t->unsignedBigInteger('ends_at');
            $t->primary(['planet_id', 'resource_type']);
        });
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE item_movements ADD CONSTRAINT item_movement_kind CHECK (
                (kind = 'award' AND quantity_delta = 1 AND round_id IS NOT NULL AND request_id IS NULL) OR
                (kind = 'use' AND quantity_delta = -1 AND round_id IS NULL AND request_id IS NOT NULL)
            )");
        }
    }

    public function down(): void
    {
        foreach (['planet_item_effects', 'item_movements', 'player_items', 'auction_bid_sources', 'auction_bids', 'auction_rounds'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('auctioneer_notifications'));
        Schema::table('planets', fn (Blueprint $t) => $t->dropColumn('has_item_effects'));
    }
};
