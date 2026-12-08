<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('alliances', function (Blueprint $table) {
            $table->unsignedTinyInteger('alliance_class')->nullable();
            $table->boolean('class_selection_used')->default(false);
            $table->timestamp('class_changed_at')->nullable();
            $table->unsignedInteger('class_revision')->default(0);
        });
        Schema::table('fleet_missions', function (Blueprint $table) {
            $table->json('speed_snapshot')->nullable();
        });
        Schema::table('planets', function (Blueprint $table) {
            $table->unsignedTinyInteger('alliance_class')->nullable();
        });
        Schema::create('alliance_class_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('class_id');
            $table->unsignedInteger('quantity')->default(0);
            $table->unique(['user_id', 'class_id']);
        });
        Schema::create('alliance_class_operations', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id')->nullable();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->unsignedBigInteger('alliance_id')->nullable()->index();
            $table->uuid('request_id');
            $table->string('action', 24);
            $table->char('payload_hash', 64);
            $table->unsignedTinyInteger('old_class')->nullable();
            $table->unsignedTinyInteger('new_class')->nullable();
            $table->unsignedInteger('cost')->default(0);
            $table->unsignedBigInteger('dark_matter_transaction_id')->nullable();
            $table->json('result');
            $table->timestamp('created_at');
            $table->unique(['user_id', 'request_id']);
        });
        Schema::create('alliance_system_operations', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->uuid('request_id');
            $table->char('payload_hash', 64);
            $table->json('result');
            $table->timestamp('created_at');
            $table->unique(['user_id', 'request_id']);
        });
    }

    public function down(): void
    {
        // Existing payments and holdings must be reconciled and refunded first;
        // rolling back the migration must not erase the ledger.
        if (DB::table('alliance_class_operations')->exists()) {
            throw new RuntimeException('Alliance classes already have transactions; disable the entry point and reconcile the ledger first.');
        }
        Schema::table('fleet_missions', fn (Blueprint $table) => $table->dropColumn('speed_snapshot'));
        Schema::table('planets', fn (Blueprint $table) => $table->dropColumn('alliance_class'));
        Schema::dropIfExists('alliance_system_operations');
        Schema::dropIfExists('alliance_class_operations');
        Schema::dropIfExists('alliance_class_items');
        Schema::table('alliances', function (Blueprint $table) {
            $table->dropColumn(['alliance_class', 'class_selection_used', 'class_changed_at', 'class_revision']);
        });
    }
};
