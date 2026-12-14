<?php

namespace App\DataExchange;

use App\Curation;
use App\StreamMessage;
use App\DataExchange\Jobs\PushMessage;
use App\DataExchange\MessageFactories\MessageFactoryInterface;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/** Scoped to approved-list imports; ordinary curation listeners keep their behavior. */
class CurationImportOutbox
{
    private bool $active = false;
    private array $events = [];

    public function capture(Curation $curation, string $eventType): bool
    {
        if (!$this->active) return false;
        $this->events[$curation->id.':'.$eventType] = [$curation, $eventType];
        return true;
    }

    public function withinImport(callable $operation): mixed
    {
        if ($this->active || DB::transactionLevel() === 0) {
            throw new LogicException('Import outbox requires a transaction and cannot be nested.');
        }
        $this->active = true;
        $this->events = [];
        try {
            $result = $operation();
            $ids = [];
            $factory = app(MessageFactoryInterface::class);
            foreach ($this->events as [$curation, $type]) {
                // Build the normal contract after all statuses/associations exist.
                // Suppress only automatic delivery of these newly persisted rows.
                $message = StreamMessage::withoutEvents(fn () => StreamMessage::create([
                    'topic' => config('dx.topics.outgoing.precuration-events'),
                    'message' => $factory->make($curation, $type),
                ]));
                $ids[] = $message->id;
            }
            DB::afterCommit(function () use ($ids) {
                foreach ($ids as $id) {
                    try {
                        PushMessage::dispatch(StreamMessage::findOrFail($id));
                    } catch (Throwable $e) {
                        // Import is committed. Preserve success and let
                        // dx:push-pending recover this durable unsent record.
                        report($e);
                    }
                }
            });
            return $result;
        } finally {
            $this->active = false;
            $this->events = [];
        }
    }
}
