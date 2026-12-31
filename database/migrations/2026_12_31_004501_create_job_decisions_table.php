<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What staff or the Hub's checks decided about a job its driver then deleted (#7468), kept
     * until the account goes. `fingerprint` is a hash of the route, cargo and completion time.
     */
    public function up(): void
    {
        Schema::create('job_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('client_id', 64);
            $table->char('fingerprint', 64);
            $table->string('review', 16)->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->boolean('staff_hidden')->default(false);
            $table->string('hub_flag_reason')->nullable();
            $table->boolean('hub_held')->default(false);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['user_id', 'client_id']);
            $table->index(['user_id', 'fingerprint']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_decisions');
    }
};
