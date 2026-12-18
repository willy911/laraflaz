<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiCancel extends Model
{
    protected $table = 'api_cancel';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];
}
