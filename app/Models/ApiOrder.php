<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiOrder extends Model
{
    protected $table = 'api_order';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];
}
