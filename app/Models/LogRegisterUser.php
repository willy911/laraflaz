<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LogRegisterUser extends Model
{
    protected $table = 'log_register_user';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'ip_address',
        'user_agent',
        'created_at',
    ];
}
