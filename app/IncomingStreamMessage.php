<?php

namespace App;

use App\Model;

class IncomingStreamMessage extends Model
{
    public $fillable = [
        'topic',
        'partition',
        'payload',
        'error_code',
        'gdm_uuid',
        'offset',
        'timestamp',
        'key',
        'source', 'raw_payload_base64', 'event_type', 'processing_state',
        'processing_attempts', 'last_attempt_at', 'processed_at',
        'processing_error', 'processing_result', 'approval_key',
        'approval_fingerprint', 'canonical_approval_key',
    ];

    protected $casts = [
        'payload' => 'object',
        'processing_result' => 'array',
        'processing_attempts' => 'integer',
        'last_attempt_at' => 'datetime',
        'processed_at' => 'datetime',
    ];

    public static function boot()
    {
        parent::boot();
    }
    
}
