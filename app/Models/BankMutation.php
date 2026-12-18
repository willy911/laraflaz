<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BankMutation extends Model
{
    protected $table = 'bank_mutation';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];

    // Kolom amount di skema bertipe varchar(50), bukan double,
    // sehingga sengaja tidak di-cast ke float (nilai dipertahankan persis).
    protected $casts = [
        'status' => 'integer',
    ];
}
