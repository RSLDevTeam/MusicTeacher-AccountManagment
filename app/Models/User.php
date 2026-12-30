<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['onboarding_drafts', 'password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    use \Spatie\Permission\Traits\HasRoles;

    /** @use HasFactory<UserFactory> */
    public const ADMIN_ROLES = ['admin', 'administrator', 'super_admin'];

    public function platformType(bool $listing): string
    {
        return in_array($this->account_type, ['teacher', 'school', 'community'], true)
            ? $this->account_type : ($listing || $this->hasRole('teacher') ? 'teacher' : 'community');
    }

    public function canBeViewedByAdmin(): bool
    {
        return $this->hasVerifiedEmail() && ! $this->can('view-dashboard');
    }

    public function hasCommunityName(): bool
    {
        return $this->name !== 'Cognito user' && ! str_contains($this->name, '@')
            && preg_match('/\p{L}.*\s+.*\p{L}/u', trim($this->name));
    }

    public static function teamTitle(int $id): string
    {
        return $id === (int) config('app.founder_id') ? 'Founder & CEO' : 'MusicTeacher.com team';
    }

    public static function administratorIds()
    {
        return self::whereHas('roles', fn ($roles) => $roles->whereIn('name', self::ADMIN_ROLES))->select('users.id');
    }

    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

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
            'onboarding_drafts' => 'array',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }
}
