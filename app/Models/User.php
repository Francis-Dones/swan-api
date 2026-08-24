<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'username',
        'email',
        'password',
        'address',
        'age',
        'vessel_name', // Added vessel_name
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'age' => 'integer',
        'password' => 'hashed', // auto-hash passwords
    ];

    /**
     * A SHORE/reviewer account with unrestricted vessel access.
     *
     * Authorisation on this schema is expressed by users.role (varchar, NOT
     * NULL, default 'user'). role === 'admin' is the shore/reviewer role;
     * every other value is CREW, scoped to its own vessel_name. This is the
     * single source of truth for that distinction -- see App\Support\VesselScope.
     */
    public function isShore(): bool
    {
        return $this->role === 'admin';
    }
}
