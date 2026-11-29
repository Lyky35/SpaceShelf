<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fork-original diplomacy layer (neutral/war between player accounts).
 * Best-effort design, NOT documented upstream — vanilla OGame has no
 * player-vs-player diplomatic states.
 */
return new class () extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('diplomacy_states', function (Blueprint $table) {
            $table->id();
            // Account pair is stored canonically: user_a_id is always the smaller user id.
            $table->integer('user_a_id', false, true);
            $table->foreign('user_a_id')->references('id')->on('users')->onDelete('cascade');
            $table->integer('user_b_id', false, true);
            $table->foreign('user_b_id')->references('id')->on('users')->onDelete('cascade');
            // 0 = neutral (default), 1 = war. See DiplomacyState::STATE_*.
            $table->tinyInteger('state')->default(0);
            // Who initiated the current state transition (null for neutral default).
            $table->integer('declared_by_user_id', false, true)->nullable();
            $table->foreign('declared_by_user_id')->references('id')->on('users')->onDelete('set null');
            // War expiry moment; null while neutral.
            $table->timestamp('war_expires_at')->nullable();
            $table->timestamps();

            $table->unique(['user_a_id', 'user_b_id']);
            $table->index('user_a_id');
            $table->index('user_b_id');
            $table->index(['state', 'war_expires_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('diplomacy_states');
    }
};
