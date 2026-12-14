<?php

namespace App\DataExchange\Commands;

use App\DataExchange\Actions\RouteGpmMessage;
use App\DataExchange\Actions\StoreGpmMessage;
use App\DataExchange\Actions\ImportApprovedGcepGenes;
use App\DataExchange\Contracts\MessageConsumer;
use App\DataExchange\Exceptions\StreamingServiceEndOfFIleException;
use Illuminate\Console\Command;
use RuntimeException;

class ConsumeGpmEvents extends Command
{
    protected $signature = 'dx:consume-gpm {--limit= : Maximum number of received messages}';
    protected $description = 'Store and route GPM events; optionally import newly received approvals';

    public function handle(StoreGpmMessage $store, RouteGpmMessage $route): int
    {
        if (!config('dx.consume') || !config('dx.gpm.consume', false)) {
            $this->info('GPM consumption is disabled.');
            return self::SUCCESS;
        }
        $limit = $this->option('limit');
        if ($limit !== null && (!ctype_digit((string) $limit) || (int) $limit < 1)) {
            $this->error('Limit must be a positive integer.');
            return self::FAILURE;
        }
        /** @var MessageConsumer $consumer */
        $consumer = app('dx.gpm.consumer');
        $consumer->addTopic(config('dx.topics.incoming.gpm-general-events'));
        $callback = function ($message) use ($consumer, $store, $route) {
            // consumeSomeMessages delegates EOF/timeout handling to its callback.
            // These are not payloads and must not be persisted or acknowledged.
            foreach (['RD_KAFKA_RESP_ERR__PARTITION_EOF', 'RD_KAFKA_RESP_ERR__TIMED_OUT'] as $name) {
                if (defined($name) && $message->err === constant($name)) {
                    throw new StreamingServiceEndOfFIleException('No more GPM messages available.');
                }
            }
            if ($message->err !== 0) {
                throw new RuntimeException('GPM transport error '.$message->err.'; consumption stopped.');
            }
            $stored = $store->handle($message);
            $consumer->acknowledge($message);
            $route->handle($stored->id);
            // Redelivery of a receipt from Phase 3 must not activate a historical
            // import. Recovery/import of stored receipts requires explicit IDs.
            if ($stored->wasRecentlyCreated && config('dx.gpm.import', false)) {
                $routed = $stored->fresh();
                if ($routed->processing_state === 'pending' && $routed->canonical_approval_key) {
                    app(ImportApprovedGcepGenes::class)->handle($routed->id);
                }
            }
        };
        if ($limit !== null) {
            $consumer->consumeSomeMessages((int) $limit, $callback);
        } else {
            $consumer->consumePresentMessages($callback);
        }
        return self::SUCCESS;
    }
}
