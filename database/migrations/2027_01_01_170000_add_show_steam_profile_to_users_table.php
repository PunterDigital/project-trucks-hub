<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** "Show my Steam profile" (#7458): off for everyone, drivers from before included. */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('show_steam_profile')->default(false)->after('show_on_map');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('show_steam_profile');
        });
    }
};
