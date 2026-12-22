<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LogLoginAdmin extends Model
{
    protected $table = 'log_login_admin';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'admin_id',
        'ip_address',
        'user_agent',
        'created_at',
    ];
}
