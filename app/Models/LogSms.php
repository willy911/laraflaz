<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LogSms extends Model
{
    protected $table = 'log_sms';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'code',
        'operator',
        'phone_number',
        'msg',
        'sms_id',
        'status',
    ];

    protected $casts = [
        'status' => 'integer',
    ];
}
