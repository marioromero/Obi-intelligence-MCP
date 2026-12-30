<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

final class PilotUser extends Authenticatable implements OAuthenticatable
{
    use HasApiTokens;

    protected $table = 'obi_pilot_users';

    protected $connection = 'obi_control';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'email',
        'name',
        'password',
        'is_active',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'bool',
        ];
    }

    public function getConnectionName(): ?string
    {
        return 'obi_control';
    }
}
