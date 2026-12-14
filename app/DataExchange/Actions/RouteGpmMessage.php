<?php

namespace App\DataExchange\Actions;

use App\IncomingStreamMessage;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

class RouteGpmMessage
{
    public function __construct(private GpmApprovalIdentity $identity) {}

    public function handle(int $id, bool $retryFailed = false): IncomingStreamMessage
    {
        // The unique canonical claim also serializes first receipts at different
        // offsets. Re-read after a competing transaction claims the approval.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                return DB::transaction(function () use ($id, $retryFailed) {
                    $message = IncomingStreamMessage::where('source', 'gpm')->lockForUpdate()->findOrFail($id);
                    if (in_array($message->processing_state, ['processed', 'ignored'])
                        || ($message->processing_state === 'failed' && !$retryFailed)
                        || ($message->processing_state === 'pending' && $message->processing_result !== null)) {
                        return $message;
                    }
                    $message->processing_attempts++;
                    $message->last_attempt_at = now();
                    $message->processing_error = null;
                    try {
                        $payload = json_decode(base64_decode($message->raw_payload_base64 ?? '', true), true, 512, JSON_THROW_ON_ERROR);
                        if (!is_array($payload) || !isset($payload['event_type']) || !is_string($payload['event_type'])
                            || $payload['event_type'] === '' || strlen($payload['event_type']) > 255) {
                            throw new InvalidArgumentException('Missing or invalid event_type.');
                        }
                        $message->event_type = $payload['event_type'];
                        if ($message->event_type !== 'gcep_final_approval') {
                            $message->processing_state = 'ignored';
                            $message->processing_result = ['reason' => 'unsupported_event_type'];
                        } else {
                            $this->deferApproval($message, $payload);
                        }
                    } catch (\JsonException|InvalidArgumentException $e) {
                        $message->processing_state = 'failed';
                        $message->processing_error = $e->getMessage();
                        $message->processing_result = ['reason' => 'invalid_payload'];
                    }
                    $message->save();
                    return $message;
                }, 3);
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt === 2) {
                    throw $e;
                }
            } catch (Throwable $e) {
                // The routing transaction rolled back. Preserve the receipt and
                // record this attempt separately; a storage failure still bubbles
                // out and stops consumption rather than losing the receipt.
                $message = DB::transaction(function () use ($id, $e) {
                    $message = IncomingStreamMessage::where('source', 'gpm')->lockForUpdate()->findOrFail($id);
                    if (in_array($message->processing_state, ['processed', 'ignored'])
                        || ($message->processing_state === 'pending' && $message->processing_result !== null)) {
                        return $message;
                    }
                    $message->update([
                        'processing_state' => 'failed',
                        'processing_attempts' => $message->processing_attempts + 1,
                        'last_attempt_at' => now(),
                        'processing_error' => get_class($e).': routing failed; see application logs.',
                        'processing_result' => ['reason' => 'routing_exception'],
                    ]);
                    return $message;
                });
                report($e);
                return $message;
            }
        }
    }

    private function deferApproval(IncomingStreamMessage $message, array $payload): void
    {
        $identity = $this->identity->handle($payload);
        $message->approval_key = $identity['key'];
        $message->approval_fingerprint = $identity['fingerprint'];
        $canonical = IncomingStreamMessage::where('canonical_approval_key', $identity['key'])->lockForUpdate()->first();
        $conflict = IncomingStreamMessage::where('approval_key', $identity['key'])
            ->where('approval_fingerprint', '!=', $identity['fingerprint'])->exists();

        if ($conflict) {
            $message->processing_state = 'failed';
            $message->processing_error = 'Conflicting content for the same logical approval; manual resolution required.';
            $message->processing_result = ['reason' => 'approval_conflict', 'canonical_message_id' => $canonical?->id];
            if ($canonical && $canonical->id !== $message->id && $canonical->processing_state !== 'processed') {
                $canonical->update([
                    'processing_state' => 'failed',
                    'processing_error' => $message->processing_error,
                    'processing_result' => ['reason' => 'approval_conflict', 'conflicting_message_id' => $message->id],
                ]);
            }
            return;
        }
        if ($canonical && $canonical->id !== $message->id) {
            $message->processing_state = 'ignored';
            $message->processing_result = ['reason' => 'duplicate_approval', 'canonical_message_id' => $canonical->id];
            return;
        }
        $message->canonical_approval_key = $identity['key'];
        $message->processing_state = 'pending';
        $message->processing_result = ['reason' => 'awaiting_gene_import_implementation'];
        // No business operation has run. In particular, never set processed_at.
    }
}
