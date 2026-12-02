<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use RSL\LaravelCognito\Contracts\AccessPolicy;
use RSL\LaravelCognito\Data\VerifiedIdentity;

class CognitoAccessPolicy implements AccessPolicy
{
    public function allows(Authenticatable $user, VerifiedIdentity $identity): bool
    {
        return $user instanceof User && $user->exists
            && $identity->emailVerified === true
            && $user->hasVerifiedEmail();
    }
}
