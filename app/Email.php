<?php

namespace App;

use App\Model;

class Email extends Model
{

    protected $guarded = [];
    protected $casts = [
        'from' => 'array',
        'sender' => 'array',
        'to' => 'array',
        'cc' => 'array',
        'bcc' => 'array',
        'reply_to' => 'array'
    ];

    public function scopeFrom($query, $from)
    {
        return $query->where('from_address', $from);
    }

    public function scopeTo($query, $to)
    {
        return $query->where('to', $to);
    }
}
