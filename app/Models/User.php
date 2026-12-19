<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use Notifiable;

    protected $table = 'user';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];

    protected $hidden = [
        'password',
        'api_key',
        'pin',
        'token',
        'log_token',
        'remember_token',
        'verification_key',
    ];

    protected $casts = [
        'balance' => 'float',
        'status' => 'integer',
        'is_verif' => 'integer',
        'is_read_popup' => 'integer',
    ];

    public function orders(): HasMany
    {
        return $this->hasMany(OrderList::class, 'user_id');
    }

    public function deposits(): HasMany
    {
        return $this->hasMany(Deposit::class, 'user_id');
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class, 'user_id');
    }
}
