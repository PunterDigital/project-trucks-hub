<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where a new driver came from (#8704): the label of the link they signed up from ('none'
     * without one) and their answer to "How did you hear about us?". Accounts that exist already
     * keep null in both, which staff see as "not recorded".
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('signup_label', 32)->nullable();
            $table->string('heard_from', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['signup_label', 'heard_from']);
        });
    }
};
