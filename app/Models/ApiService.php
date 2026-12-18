<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiService extends Model
{
    protected $table = 'api_service';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];
}
