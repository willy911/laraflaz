<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiRefill extends Model
{
    protected $table = 'api_refill';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];
}
