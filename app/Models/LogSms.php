<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LogSms extends Model
{
    protected $table = 'log_sms';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'status' => 'integer',
    ];
}
