<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AutoDesc extends Model
{
    protected $table = 'auto_desc';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];
}
