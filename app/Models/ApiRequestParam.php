<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiRequestParam extends Model
{
    protected $table = 'api_request_param';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];
}
