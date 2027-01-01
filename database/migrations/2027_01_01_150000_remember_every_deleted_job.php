<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every deleted job leaves its id and the company it was driven for (#8334), so a job that is
     * sent again stays with that company. Only jobs that were turned down have a fingerprint.
     * `company_known` is false on the records from before, which didn't say which company it was.
     */
    public function up(): void
    {
        Schema::table('job_decisions', function (Blueprint $table) {
            $table->char('fingerprint', 64)->nullable()->change();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('company_known')->default(false);
        });
    }

    public function down(): void
    {
        DB::table('job_decisions')->whereNull('fingerprint')->delete();

        Schema::table('job_decisions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('company_id');
            $table->dropColumn('company_known');
            $table->char('fingerprint', 64)->nullable(false)->change();
        });
    }
};
