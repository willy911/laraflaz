<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Child extends Model
{
    protected $table = 'child';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];
}
