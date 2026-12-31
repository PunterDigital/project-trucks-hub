<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Failed jobs stored before #7439 can hold a company's Discord webhook URL in the error text. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('failed_jobs')->where('exception', 'like', '%/api/webhooks/%')->lazyById(100)->each(function (object $row): void {
            $masked = preg_replace('#/api/webhooks/\d+/[\w-]+#', '/api/webhooks/{webhook}', $row->exception);

            DB::table('failed_jobs')->where('id', $row->id)->update([
                'exception' => $masked ?? 'Removed: this error held a Discord webhook address.',
            ]);
        });
    }

    public function down(): void
    {
        // The addresses are gone for good.
    }
};
