<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LogLoginUser extends Model
{
    protected $table = 'log_login_user';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];
}
