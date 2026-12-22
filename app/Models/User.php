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

    /**
     * Allowlist kolom nyata yang boleh diisi massal. `id` dan
     * `remember_token` sengaja tidak termasuk (diatur internal Laravel
     * atau lewat forceFill).
     *
     * @var list<string>
     */
    protected $fillable = [
        'username',
        'password',
        'full_name',
        'email',
        'balance',
        'level',
        'status',
        'api_key',
        'whatsapp_number',
        'pin',
        'verification_key',
        'is_verif',
        'log_token',
        'token',
        'created_at',
        'updated_at',
        'is_read_popup',
        'mode',
        'layout',
        'whitelist_ip',
    ];

    protected $hidden = [
        'password',
        'api_key',
        'pin',
        'token',
        'log_token',
        'remember_token',
        'verification_key',
        'whitelist_ip',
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
