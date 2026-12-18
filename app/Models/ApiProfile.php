<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiProfile extends Model
{
    protected $table = 'api_profile';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];
}
