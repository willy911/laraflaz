<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BankAccount extends Model
{
    protected $table = 'bank_account';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];
}
