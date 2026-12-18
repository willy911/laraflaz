<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiStatus extends Model
{
    protected $table = 'api_status';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];
}
