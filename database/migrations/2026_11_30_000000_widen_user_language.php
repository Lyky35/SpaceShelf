<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('lang', 16)->change();
        });
    }

    public function down(): void
    {
        if (DB::table('users')->whereRaw('length(lang) > 2')->exists()) {
            throw new RuntimeException('Some accounts still use regional language codes, the language column cannot be shortened back to two characters.');
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('lang', 2)->change();
        });
    }
};
