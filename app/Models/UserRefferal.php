<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserRefferal extends Model
{
    protected $table = 'user_refferal';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'user_refferal_id',
        'created_at',
        'updated_at',
    ];
}
