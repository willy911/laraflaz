<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CookieLegacy extends Model
{
    protected $table = 'cookie';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];
}
