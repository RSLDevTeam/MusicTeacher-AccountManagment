<?php

namespace App\Models\API;

use Database\Factories\API\ApiUserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Tymon\JWTAuth\Contracts\JWTSubject;

/**
 * @property int $id
 * @property string $email
 * @property string $password
 */
#[Fillable(['email', 'password'])]
#[Hidden(['password'])]
class ApiUser extends Authenticatable implements JWTSubject
{
    /** @use HasFactory<ApiUserFactory> */
    use HasFactory;

    public function getJWTIdentifier(): int
    {
        return $this->getKey();
    }

    /**
     * @return array{}
     */
    public function getJWTCustomClaims(): array
    {
        return [];
    }
}
