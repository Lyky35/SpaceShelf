<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the public (universe-wide) chat channel to the existing chat_messages table.
 *
 * Fork-original addition, best-effort (NOT documented upstream): the upstream chat
 * only knows direct messages and alliance channels. The public channel carries
 * free chat from every player plus system announcements (war declarations,
 * moon creations, expedition "Best Picture Of The Universe" awards).
 *
 * Existing rows keep channel = NULL (their meaning is still defined purely by
 * recipient_id / alliance_id), so no backfill is needed.
 */
return new class () extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('chat_messages', function (Blueprint $table): void {
            // Channel marker; 'public' for the universe channel, NULL for legacy DM/alliance rows.
            $table->string('channel', 16)->nullable()->index();
            // Display name for system announcements (rows without a sending user).
            $table->string('sender_name', 64)->nullable();
            // System announcements have no sending user account.
            $table->integer('sender_id', false, true)->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table): void {
            // Best effort: fails if system announcements (NULL sender) exist.
            $table->integer('sender_id', false, true)->nullable(false)->change();
            $table->dropColumn(['channel', 'sender_name']);
        });
    }
};
