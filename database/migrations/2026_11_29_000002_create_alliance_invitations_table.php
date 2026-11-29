<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('alliance_invitations', function (Blueprint $table) {
            $table->id();
            // Foreign key to the alliance extending the invitation
            $table->unsignedBigInteger('alliance_id');
            $table->foreign('alliance_id')->references('id')->on('alliances')->onDelete('cascade');
            // Foreign key to the invited user
            $table->integer('user_id', false, true);
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            // Foreign key to the member who sent the invitation
            $table->integer('invited_by_user_id', false, true);
            $table->foreign('invited_by_user_id')->references('id')->on('users')->onDelete('cascade');
            // Status: 0 = pending, 1 = accepted, 2 = declined
            $table->tinyInteger('status')->default(0);
            $table->timestamps();

            // Add indexes for performance
            $table->index(['alliance_id', 'status']);
            $table->index(['user_id', 'status']);
            // Prevent duplicate invitations to the same user from the same alliance
            $table->unique(['alliance_id', 'user_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('alliance_invitations');
    }
};
