<?php

namespace App\DataExchange\Actions;

use App\IncomingStreamMessage;
use RuntimeException;

class StoreGpmMessage
{
    /** Called outside the routing transaction so failed routing cannot lose receipt. */
    public function handle($message): IncomingStreamMessage
    {
        if ($message->topic_name !== config('dx.topics.incoming.gpm-general-events')
            || !is_numeric($message->partition) || $message->partition < 0
            || !is_numeric($message->offset) || $message->offset < 0) {
            throw new RuntimeException('Invalid GPM transport metadata; message not acknowledged.');
        }
        $key = 'gpm:transport:'.hash('sha256', json_encode([
            $message->topic_name, (int) $message->partition, (int) $message->offset,
        ], JSON_THROW_ON_ERROR));
        $raw = $message->payload === null ? null : base64_encode($message->payload);
        $payload = json_decode($message->payload ?? '');

        $stored = IncomingStreamMessage::firstOrCreate(['key' => $key], [
            'source' => 'gpm',
            'topic' => $message->topic_name,
            'partition' => $message->partition,
            'offset' => $message->offset,
            'timestamp' => $message->timestamp ?? null,
            'error_code' => 0,
            'payload' => is_object($payload) ? $payload : null,
            'raw_payload_base64' => $raw,
            'processing_state' => 'pending',
            'processing_attempts' => 0,
        ]);
        if ($stored->source !== 'gpm' || $stored->raw_payload_base64 !== $raw) {
            throw new RuntimeException('Conflicting payload at GPM transport identity '.$stored->id.'; original retained.');
        }

        return $stored;
    }
}
