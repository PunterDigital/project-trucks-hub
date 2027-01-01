<?php

use App\Models\User;
use App\Notifications\HubNotice;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * One bell notice for every driver whose page linked to their Steam profile until now (#7458).
     * Someone who already has it is skipped, so a second run after a failed one adds no copies.
     */
    public function up(): void
    {
        $told = DB::table('notifications')
            ->where('notifiable_type', User::class)
            ->where('data', 'like', '%"type":"steam_profile_hidden"%')
            ->pluck('notifiable_id')
            ->flip();

        DB::table('users')
            ->whereNotNull('steam_id')
            ->whereNotNull('username')
            ->whereNull('suspended_at')
            ->select('id')
            ->chunkById(500, function ($users) use ($told): void {
                $now = now();

                DB::table('notifications')->insert($users
                    ->reject(fn (object $user) => $told->has($user->id))
                    ->map(fn (object $user) => [
                        'id' => (string) Str::uuid(),
                        'type' => HubNotice::class,
                        'notifiable_type' => User::class,
                        'notifiable_id' => $user->id,
                        'data' => json_encode([
                            'type' => 'steam_profile_hidden',
                            'message' => 'Your driver page no longer links to your Steam profile. To show it again, turn on “Show my Steam profile” under Settings → Profile.',
                            'url' => route('profile.edit'),
                        ], JSON_THROW_ON_ERROR),
                        'read_at' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])
                    ->values()
                    ->all());
            });
    }

    public function down(): void
    {
        DB::table('notifications')->where('data', 'like', '%"type":"steam_profile_hidden"%')->delete();
    }
};
