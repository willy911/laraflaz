<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Ticket extends Model
{
    protected $table = 'ticket';

    protected $primaryKey = 'id';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'type',
        'subject',
        'status',
        'is_read_admin',
        'is_read_user',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'is_read_admin' => 'integer',
        'is_read_user' => 'integer',
    ];

    public function replies(): HasMany
    {
        return $this->hasMany(TicketReply::class, 'ticket_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
