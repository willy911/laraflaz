<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReplaceKeyword extends Model
{
    protected $table = 'replace_keyword';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];
}
