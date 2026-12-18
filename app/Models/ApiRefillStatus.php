<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiRefillStatus extends Model
{
    protected $table = 'api_refill_status';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];
}
