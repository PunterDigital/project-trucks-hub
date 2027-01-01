<?php

namespace App\Models;

use App\Achievements\Progress;
use App\Achievements\TopTenWeeks;
use App\Admin\StaffLog;
use App\Enums\HeardFrom;
use App\Enums\NoticeType;
use App\Http\Controllers\SitemapController;
use App\Support\CompanyRoster;
use App\Support\ImageStore;
use App\Support\LinkPreview;
use App\Support\SignupLabel;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $username
 * @property string|null $steam_id
 * @property string|null $avatar_url
 * @property string|null $avatar_path
 * @property bool $profile_private
 * @property bool $is_staff
 * @property bool $show_on_map
 * @property bool $show_steam_profile
 * @property int $level
 * @property float $earned_km counted km incl. while suspended (Progress::refresh, #5734)
 * @property int $earned_jobs
 * @property Carbon|null $suspended_at
 * @property list<string>|null $mail_opt_outs
 * @property list<string>|null $bell_opt_outs
 * @property string|null $suspension_reason
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property Carbon|null $password_set_at
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property string|null $home_feed
 * @property string|null $signup_label {@see SignupLabel}; null for accounts from before #8704
 * @property HeardFrom|null $heard_from
 * @property-read CompanyMember|null $membership
 * @property-read LiveStatus|null $liveStatus
 */
#[Fillable(['name', 'email', 'password', 'username', 'profile_private', 'show_on_map', 'show_steam_profile'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'signup_label', 'heard_from'])]
class User extends Authenticatable implements FilamentUser, MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'password_set_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'profile_private' => 'boolean',
            'is_staff' => 'boolean',
            'show_on_map' => 'boolean',
            'show_steam_profile' => 'boolean',
            'earned_km' => 'float',
            'earned_jobs' => 'integer',
            'suspended_at' => 'datetime',
            'mail_opt_outs' => 'array',
            'bell_opt_outs' => 'array',
            'heard_from' => HeardFrom::class,
        ];
    }

    /**
     * Whether this driver gets the email for `$type` (#4643). Every emailed type is on until
     * they switch it off in Settings → Notifications.
     */
    public function wantsMail(NoticeType $type): bool
    {
        return $type->emails() && ! in_array($type->value, $this->mail_opt_outs ?? [], true);
    }

    /**
     * Whether this driver gets `$type` under the bell (#5224). Only `NoticeType::bellOptional()`
     * types can be switched off; everything else always rings.
     */
    public function wantsBell(NoticeType $type): bool
    {
        return ! $type->bellOptional() || ! in_array($type->value, $this->bell_opt_outs ?? [], true);
    }

    /**
     * Suspended by staff (#4651): can't sign in, linked apps revoked, hidden from every public
     * page and from stats until staff lift it.
     */
    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    /**
     * The admin panel (#4664): staff with two-factor authentication on. `AdminAuthenticate` turns
     * everyone else away first (404, or Settings → Security for staff without 2FA); this is
     * Filament's own check behind it.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->is_staff && $this->two_factor_confirmed_at !== null && ! $this->isSuspended();
    }

    protected static function booted(): void
    {
        // Sanctum tokens hang off a morph, so no foreign key removes them: linked apps must
        // stop working the moment the account goes (#4641). Everything else cascades.
        static::deleting(function (User $user) {
            $user->tokens()->delete();
            $user->notifications()->delete();
            // No foreign key on either (#7456): a reset link that wasn't used, and signed-in browsers.
            DB::table((string) config('auth.passwords.users.table', 'password_reset_tokens'))->where('email', $user->email)->delete();
            if (config('session.driver') === 'database') {
                DB::table((string) config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
            }
            // While `staff_id` still points here: only the account's number stays in the staff log.
            StaffLog::forget($user);
            // Before `created_by` is nulled: a deleted account's company links stop working (#7475).
            CompanyRoster::revokeAllInvitesOf($user);
            ImageStore::delete($user->avatar_path);
            // Their jobs go by cascade, with no model events: "Top ten" weeks they were in (#5732).
            TopTenWeeks::forgetUser($user);
            LinkPreview::forgetJobsOf($user);
        });
        // The profile's own preview image, and its line in the sitemap (#7445).
        static::deleted(function (User $user) {
            LinkPreview::forget('driver', $user->id);
            SitemapController::forget();
        });

        // Going private or being suspended (or back) changes who is on every week's board.
        static::updated(function (User $user) {
            if ($user->wasChanged(['profile_private', 'suspended_at'])) {
                SitemapController::forget();
                TopTenWeeks::forgetUser($user);
            }
        });
    }

    /** The picture pages show (#4644): an upload first, else the Steam one. */
    public function avatar(): ?string
    {
        return ImageStore::url($this->avatar_path) ?? $this->avatar_url;
    }

    /** The Steam profile for the driver page (#7458): only while "Show my Steam profile" is on. */
    public function publicSteamUrl(): ?string
    {
        return $this->show_steam_profile && $this->steam_id !== null
            ? 'https://steamcommunity.com/profiles/'.$this->steam_id
            : null;
    }

    public function getRouteKeyName(): string
    {
        return 'username';
    }

    /** @return HasMany<DriverAchievement, $this> */
    public function achievements(): HasMany
    {
        return $this->hasMany(DriverAchievement::class);
    }

    /** @return HasOne<CompanyMember, $this> */
    public function membership(): HasOne
    {
        return $this->hasOne(CompanyMember::class);
    }

    /** @return HasMany<Delivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }

    /** @return HasOne<LiveStatus, $this> */
    public function liveStatus(): HasOne
    {
        return $this->hasOne(LiveStatus::class);
    }

    /**
     * Drivers this one follows (#4647). A follow of someone they can no longer see (a private
     * driver who left their company) stays stored but counts nowhere: use {@see followingCount()}
     * and `visibleTo()` on the followed side.
     *
     * @return BelongsToMany<User, $this>
     */
    public function following(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'follows', 'follower_id', 'followed_id')->withTimestamps();
    }

    /** @return BelongsToMany<User, $this> */
    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'follows', 'followed_id', 'follower_id')->withTimestamps();
    }

    public function isFollowing(User $driver): bool
    {
        return $this->following()->whereKey($driver->id)->exists();
    }

    /** Follows that are live: drivers this one can still see. */
    public function followingCount(): int
    {
        return $this->following()->visibleTo($this)->count();
    }

    /** Followers who can still see this driver (all of them, unless the profile is private). */
    public function followerCount(): int
    {
        $companyId = $this->companyId();

        return $this->followers()
            ->whereNull('users.suspended_at')
            ->when($this->profile_private, fn (Builder $q) => $companyId === null
                ? $q->whereRaw('1 = 0')
                : $q->whereHas('membership', fn (Builder $m) => $m->where('company_id', $companyId)))
            ->count();
    }

    /**
     * Whether the driver chose a password. Steam sign-ups get a random one nobody knows,
     * so they confirm with Steam (or a passkey) instead until they set one (#4672).
     */
    public function hasPassword(): bool
    {
        return $this->password_set_at !== null;
    }

    /**
     * After the answer (#7428): the form takes as long with an account as without one.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        defer(fn () => $this->notify(new ResetPassword($token)))->always();
    }

    /** Set a password the driver chose and remember that they did. */
    public function setChosenPassword(string $password): void
    {
        $this->forceFill(['password' => $password, 'password_set_at' => now()])->save();
    }

    public function companyId(): ?int
    {
        return $this->membership?->company_id;
    }

    /**
     * Drivers `$viewer` may see: public profiles, themselves, and private ones in their company.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeVisibleTo(Builder $query, ?User $viewer): Builder
    {
        $companyId = $viewer?->companyId();

        return $query->whereNull('users.suspended_at')->where(function (Builder $q) use ($viewer, $companyId) {
            $q->where('users.profile_private', false);

            if ($viewer !== null) {
                $q->orWhere('users.id', $viewer->id);
            }

            if ($companyId !== null) {
                $q->orWhereHas('membership', fn (Builder $m) => $m->where('company_id', $companyId));
            }
        });
    }

    /** Whether `$viewer` may see this driver's profile and jobs. */
    public function isVisibleTo(?User $viewer): bool
    {
        if ($this->isSuspended()) {
            return false;
        }

        if (! $this->profile_private) {
            return true;
        }

        if ($viewer === null) {
            return false;
        }

        if ($viewer->is($this)) {
            return true;
        }

        $companyId = $this->companyId();

        return $companyId !== null && $companyId === $viewer->companyId();
    }

    /**
     * The fields any page may show about a driver. Never send the model itself: it carries the
     * email and whatever relations a controller loaded.
     *
     * @return array<string, mixed>
     */
    public function publicSummary(): array
    {
        $company = $this->membership?->company;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'avatar' => $this->avatar(),
            // Levels (#4645): kept in step with the driver's counted distance by Progress.
            'level' => (int) ($this->level ?? 1),
            'rank' => Progress::rank((int) ($this->level ?? 1)),
            'company' => $company?->summary(),
        ];
    }

    /**
     * {@see self::publicSummary()} where a private driver still shows by name, such as next to
     * a comment (#7420): no id, level or company for someone who can't see their profile.
     *
     * @return array<string, mixed>
     */
    public function summaryFor(?User $viewer): array
    {
        $summary = $this->publicSummary();

        return $this->isVisibleTo($viewer)
            ? $summary
            : ['name' => $summary['name'], 'username' => $summary['username'], 'avatar' => $summary['avatar']];
    }
}
