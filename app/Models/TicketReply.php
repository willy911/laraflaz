<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketReply extends Model
{
    protected $table = 'ticket_reply';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];
}
