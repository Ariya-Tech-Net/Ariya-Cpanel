<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * A panel operator. There is one role: every admin can manage everything the
 * panel can touch, because every screen ends in the same root helper anyway.
 */
class Admin extends Authenticatable
{
    use HasApiTokens;

    protected $fillable = ['name', 'email', 'password', 'last_login_at', 'telegram_notify'];

    protected $hidden = ['password', 'remember_token', 'telegram_chat_id', 'two_factor_secret', 'two_factor_recovery'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'telegram_notify' => 'boolean',
            'telegram_linked_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'telegram_approve' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }
}
