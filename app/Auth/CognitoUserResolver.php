<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RSL\LaravelCognito\Contracts\UserResolver;
use RSL\LaravelCognito\Data\VerifiedIdentity;
use RSL\LaravelCognito\Exceptions\CognitoException;
use RSL\LaravelCognito\Services\RoleRules;

class CognitoUserResolver implements UserResolver
{
    public function __construct(private RoleRules $roles) {}

    public function resolve(VerifiedIdentity $identity): Authenticatable
    {
        if ($identity->emailVerified !== true || $identity->email === null
            || ! filter_var($identity->email, FILTER_VALIDATE_EMAIL)
            || Str::length($identity->email) > 255) {
            throw new CognitoException('verified_email_required');
        }

        try {
            return $this->resolveIdentity($identity);
        } catch (UniqueConstraintViolationException) {
            return $this->resolveIdentity($identity);
        }
    }

    private function resolveIdentity(VerifiedIdentity $identity): User
    {
        return DB::transaction(function () use ($identity): User {
            $link = DB::table('cognito_identities')
                ->where('issuer', $identity->issuer)
                ->where('subject', $identity->subject)
                ->first();

            $user = $link === null ? new User : User::query()->lockForUpdate()->whereKey($link->user_id)->first();

            if ($user === null) {
                throw new CognitoException('local_account_deleted');
            }

            $email = Str::lower($identity->email);
            $collision = User::query()->whereRaw('lower(email) = ?', [$email]);

            if ($user->exists) {
                $collision->whereKeyNot($user->id);
            }

            if ($collision->exists()) {
                throw new CognitoException('account_link_required');
            }

            if (! $user->exists) {
                $user->account_type = 'undecided';
                $user->password = Str::random(80);
            }

            $user->email = $email;
            $user->email_verified_at = Carbon::now();
            if (! $user->has_local_name) {
                $user->name = Str::substr($identity->name
                    ?? (trim(($identity->givenName ?? '').' '.($identity->familyName ?? '')) ?: ($identity->username ?? 'Cognito user')), 0, 255);
            }
            $user->save();

            if ($link === null) {
                DB::table('cognito_identities')->insert([
                    'issuer' => $identity->issuer,
                    'subject' => $identity->subject,
                    'user_id' => $user->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $this->roles->apply($user, $identity);
            $claim = config('cognito.roles.claim');
            if (is_string($claim)) {
                DB::table('cognito_identities')->where('issuer', $identity->issuer)->where('subject', $identity->subject)
                    ->update(['last_roles' => json_encode($this->roles->values($identity->claim($claim)), JSON_THROW_ON_ERROR)]);
            }

            $profiles = DB::table('imported_teacher_profiles');
            if (! $user->can('view-dashboard') && ! $profiles->clone()->where('user_id', $user->id)->exists()) {
                $profiles->where('email', $email)->whereNull('linked_at')->whereNull('user_id')->update([
                    'user_id' => $user->id,
                    'linked_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return $user;
        }, 3);
    }
}
