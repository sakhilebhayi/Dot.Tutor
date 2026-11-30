<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Domain\Safety\Models\GuardianLink;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Jetstream\HasProfilePhoto;
use Laravel\Jetstream\HasTeams;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasProfilePhoto;
    use HasTeams;
    use Notifiable;
    use TwoFactorAuthenticatable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var array<int, string>
     */
    protected $appends = [
        'profile_photo_url',
    ];

    /**
     * Initials drawn locally (R-47 security S-30): Jetstream's default sent every viewer's browser, with the person's
     * initials, to ui-avatars.com, a third party the enforced CSP now blocks anyway.
     */
    protected function defaultProfilePhotoUrl(): string
    {
        $initials = mb_strtoupper(collect(preg_split('/\s+/', trim((string) $this->name)) ?: [])
            ->filter()->take(2)->map(fn (string $part) => mb_substr($part, 0, 1))->join(''));
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64">'
            .'<rect width="64" height="64" fill="#e3ece7"/><text x="32" y="40" font-family="sans-serif" font-size="24"'
            .' text-anchor="middle" fill="#1d3a2f">'.e($initials ?: '?').'</text></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /**
     * Whether this person is an active guardian of at least one learner. Asked by the shell, search, role home and age
     * resolver on the same page, so it is read once per user per request (EA audit P-08: four identical queries).
     */
    public function hasActiveGuardianLinks(): bool
    {
        return once(fn (): bool => class_exists(GuardianLink::class)
            && GuardianLink::query()->where('guardian_id', $this->id)->active()->exists());
    }

    /**
     * Whether this person has a tutor profile (any status). The shell header, the role home and search ask it on every
     * page, so it is read once per user per request (EA-9 N-03). Code that creates a profile and then needs a fresh
     * answer in the same request asks `tutorProfile()->exists()` directly.
     */
    public function hasTutorProfile(): bool
    {
        return once(fn (): bool => $this->tutorProfile()->exists());
    }

    /** @return HasOne<TutorProfile, $this> */
    public function tutorProfile(): HasOne
    {
        return $this->hasOne(TutorProfile::class);
    }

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
            'is_platform_operator' => 'boolean',
        ];
    }
}
