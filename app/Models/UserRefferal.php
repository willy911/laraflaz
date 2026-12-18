<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserRefferal extends Model
{
    protected $table = 'user_refferal';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];
}
