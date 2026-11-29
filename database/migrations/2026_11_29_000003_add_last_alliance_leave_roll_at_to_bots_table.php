<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Dice clock for the bot alliance leaving rule (fork-original D-9):
     * when the heartbeat last rolled the weekly "quit the alliance" chance
     * for this bot. Null means never rolled.
     */
    public function up(): void
    {
        Schema::table('bots', function (Blueprint $table): void {
            $table->timestamp('last_alliance_leave_roll_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bots', function (Blueprint $table): void {
            $table->dropColumn('last_alliance_leave_roll_at');
        });
    }
};
