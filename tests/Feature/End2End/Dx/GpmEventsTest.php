<?php

namespace Tests\Feature\End2End\Dx;

use App\Curation;
use App\IncomingStreamMessage;
use App\DataExchange\Actions\GpmApprovalIdentity;
use App\DataExchange\Actions\RouteGpmMessage;
use App\DataExchange\Actions\StoreGpmMessage;
use App\DataExchange\Events\Received;
use App\DataExchange\Testing\TestConsumer;
use Illuminate\Support\Facades\Event;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class GpmEventsTest extends TestCase
{
    private function payload(): array
    {
        return [
            'event_type' => 'gcep_final_approval', 'schema_version' => '2.0.2',
            'date' => '2026-11-23 05:00:00',
            'data' => [
                'date_approved' => '2026-11-23T05:00:00.000000Z',
                'group' => [
                    'uuid' => '80a5764f-2ba6-41c6-814f-0a230442f943',
                    'affiliation_id' => '40180', 'type' => 'gcep', 'status' => 'applying',
                ],
                'scope' => ['genes' => [
                    ['hgnc_id' => 6585, 'gene_symbol' => 'LHCGR'],
                    ['hgnc_id' => 13189, 'gene_symbol' => 'ZP3'],
                ]],
            ],
        ];
    }

    private function message($payload = null, int $offset = 10): object
    {
        return (object) [
            'topic_name' => config('dx.topics.incoming.gpm-general-events'),
            'partition' => 0, 'offset' => $offset, 'timestamp' => 1795410000000, 'err' => 0,
            'payload' => is_string($payload) ? $payload : json_encode($payload ?? $this->payload()),
        ];
    }

    private function consume(array $messages): TestConsumer
    {
        config(['dx.consume' => true, 'dx.gpm.consume' => true]);
        $consumer = new TestConsumer($messages);
        $this->instance('dx.gpm.consumer', $consumer);
        $this->artisan('dx:consume-gpm')->assertSuccessful();
        return $consumer;
    }

    public function test_gpm_defaults_disabled_and_does_not_construct_a_consumer(): void
    {
        $this->assertFalse(config('dx.gpm.consume'));
        $this->assertSame('gpm-general-events', config('dx.topics.incoming.gpm-general-events'));
        app()->bind('dx.gpm.consumer', fn () => throw new RuntimeException('Must not connect'));
        $this->artisan('dx:consume-gpm')->expectsOutput('GPM consumption is disabled.')->assertSuccessful();
    }

    public function test_global_disable_also_prevents_gpm_consumption(): void
    {
        config(['dx.consume' => false, 'dx.gpm.consume' => true]);
        app()->bind('dx.gpm.consumer', fn () => throw new RuntimeException('Must not connect'));
        $this->artisan('dx:consume-gpm')->assertSuccessful();
    }

    public function test_requires_a_distinct_group_before_constructing_kafka(): void
    {
        config(['dx.gpm.group' => config('dx.group')]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('distinct from DX_GROUP');
        app('dx.gpm.consumer');
    }

    public function test_receipt_uses_configured_topic_and_remains_pending_without_creating_curations(): void
    {
        Event::fake([Received::class]);
        config(['dx.topics.incoming.gpm-general-events' => 'gpm-test-topic']);
        $before = Curation::count();
        $consumer = $this->consume([$this->message()]);
        $stored = IncomingStreamMessage::where('source', 'gpm')->sole();
        $this->assertSame(['gpm-test-topic'], $consumer->topics);
        $this->assertCount(1, $consumer->acknowledged);
        $this->assertSame('pending', $stored->processing_state);
        $this->assertSame('gcep_final_approval', $stored->event_type);
        $this->assertSame(1, $stored->processing_attempts);
        $this->assertNotNull($stored->last_attempt_at);
        $this->assertNull($stored->processed_at);
        $this->assertNull($stored->gdm_uuid);
        $this->assertSame('awaiting_gene_import_implementation', $stored->processing_result['reason']);
        $this->assertSame($before, Curation::count());
        Event::assertNotDispatched(Received::class);
    }

    public function test_acknowledgment_occurs_after_storage_and_before_routing(): void
    {
        config(['dx.consume' => true, 'dx.gpm.consume' => true]);
        $consumer = new class([$this->message()]) extends TestConsumer {
            public function acknowledge($message): void
            {
                $stored = IncomingStreamMessage::where('source', 'gpm')->sole();
                if ($stored->processing_state !== 'pending' || $stored->processing_attempts !== 0) {
                    throw new RuntimeException('Wrong acknowledgment order');
                }
                parent::acknowledge($message);
            }
        };
        $this->instance('dx.gpm.consumer', $consumer);
        $this->artisan('dx:consume-gpm')->assertSuccessful();
        $this->assertCount(1, $consumer->acknowledged);
    }

    public function test_unrelated_events_are_retained_and_ignored(): void
    {
        $this->consume([$this->message(['event_type' => 'member_updated'])]);
        $stored = IncomingStreamMessage::where('source', 'gpm')->sole();
        $this->assertSame('ignored', $stored->processing_state);
        $this->assertNull($stored->approval_key);
        $this->assertNull($stored->processed_at);
    }

    public function test_malformed_bytes_and_missing_fields_are_retained_as_failed(): void
    {
        $payloads = ['{broken', "\xff\xfe", '{}', 'null', '{"event_type":"gcep_final_approval"}'];
        $messages = [];
        foreach ($payloads as $i => $payload) {
            $messages[] = $this->message($payload, $i);
        }
        $consumer = $this->consume($messages);
        $this->assertCount(count($payloads), $consumer->acknowledged);
        foreach (IncomingStreamMessage::where('source', 'gpm')->orderBy('offset')->get() as $i => $stored) {
            $this->assertSame($payloads[$i], base64_decode($stored->raw_payload_base64));
            $this->assertSame('failed', $stored->processing_state);
            $this->assertNotEmpty($stored->processing_error);
            $this->assertNull($stored->processed_at);
        }
    }

    public function test_same_transport_delivery_is_stored_and_routed_once(): void
    {
        $message = $this->message();
        $consumer = $this->consume([$message, clone $message]);
        $this->assertCount(2, $consumer->acknowledged);
        $stored = IncomingStreamMessage::where('source', 'gpm')->sole();
        $this->assertSame(1, $stored->processing_attempts);
        app(RouteGpmMessage::class)->handle($stored->id);
        $this->assertSame(1, $stored->fresh()->processing_attempts);
    }

    public function test_business_duplicates_ignore_order_and_irrelevant_information(): void
    {
        $payload = $this->payload();
        $payload['data']['scope']['genes'] = array_reverse($payload['data']['scope']['genes']);
        $payload['data']['scope']['genes'][0]['hgnc_id'] = 'HGNC:13189';
        $payload['data']['group']['description'] = 'Changed description';
        $payload['data']['members'] = []; // No real member information in fixtures.
        $payload['data']['date_approved'] = '2026-11-23T00:00:00-05:00';
        $this->consume([$this->message(), $this->message($payload, 11)]);
        $rows = IncomingStreamMessage::where('source', 'gpm')->orderBy('offset')->get();
        $this->assertSame($rows[0]->approval_fingerprint, $rows[1]->approval_fingerprint);
        $this->assertSame('pending', $rows[0]->processing_state);
        $this->assertSame('ignored', $rows[1]->processing_state);
        $this->assertSame($rows[0]->id, $rows[1]->processing_result['canonical_message_id']);
    }

    public function test_changed_genes_or_affiliation_fail_both_receipts_for_review(): void
    {
        $payload = $this->payload();
        $payload['data']['scope']['genes'][] = ['hgnc_id' => 3969, 'gene_symbol' => 'FSHR'];
        $this->consume([$this->message(), $this->message($payload, 11)]);
        $rows = IncomingStreamMessage::where('source', 'gpm')->get();
        foreach ($rows as $row) {
            $this->assertSame('failed', $row->processing_state);
            $this->assertSame('approval_conflict', $row->processing_result['reason']);
        }
        $this->assertNotEquals($rows[0]->approval_fingerprint, $rows[1]->approval_fingerprint);
        $this->artisan('dx:retry-gpm', ['ids' => [$rows[0]->id]])->assertFailed();
        $this->assertSame('failed', $rows[0]->fresh()->processing_state);

        $identity = app(GpmApprovalIdentity::class);
        $payload = $this->payload();
        $before = $identity->handle($payload);
        $payload['data']['group']['affiliation_id'] = '99999';
        $after = $identity->handle($payload);
        $this->assertSame($before['key'], $after['key']);
        $this->assertNotSame($before['fingerprint'], $after['fingerprint']);
    }

    public function test_processing_exception_is_recorded_and_explicit_retry_can_recover(): void
    {
        $identity = Mockery::mock(GpmApprovalIdentity::class);
        $identity->shouldReceive('handle')->once()->andThrow(new RuntimeException('Temporary routing failure'));
        $this->instance(GpmApprovalIdentity::class, $identity);
        $this->consume([$this->message()]);
        $stored = IncomingStreamMessage::where('source', 'gpm')->sole();
        $this->assertSame('failed', $stored->processing_state);
        $this->assertSame('routing_exception', $stored->processing_result['reason']);
        $this->assertSame(1, $stored->processing_attempts);
        $this->instance(GpmApprovalIdentity::class, new GpmApprovalIdentity());
        $this->artisan('dx:retry-gpm', ['ids' => [$stored->id]])->assertSuccessful();
        $this->assertSame('pending', $stored->fresh()->processing_state);
        $this->assertSame(2, $stored->fresh()->processing_attempts);
        $this->assertNull($stored->fresh()->processing_error);
        $this->assertNull($stored->fresh()->processed_at);
    }

    public function test_pending_receipt_can_be_recovered_without_broker_access(): void
    {
        $stored = app(StoreGpmMessage::class)->handle($this->message());
        $this->assertSame(0, $stored->processing_attempts);
        $this->artisan('dx:retry-gpm', ['ids' => [$stored->id]])->assertSuccessful();
        $this->assertSame('pending', $stored->fresh()->processing_state);
        $this->assertSame(1, $stored->fresh()->processing_attempts);
    }

    public function test_retry_rejects_legacy_rows_and_does_not_touch_the_batch(): void
    {
        $legacy = factory(IncomingStreamMessage::class)->create();
        $stored = app(StoreGpmMessage::class)->handle($this->message());
        $this->assertNull($legacy->processing_state);
        $this->artisan('dx:retry-gpm', ['ids' => [$stored->id, $legacy->id]])->assertFailed();
        $this->assertSame(0, $stored->fresh()->processing_attempts);
        $this->assertNull($legacy->fresh()->source);
    }

    public function test_storage_failure_stops_before_acknowledgment(): void
    {
        config(['dx.consume' => true, 'dx.gpm.consume' => true]);
        $consumer = new TestConsumer([$this->message(), $this->message(null, 11)]);
        $this->instance('dx.gpm.consumer', $consumer);
        $store = Mockery::mock(StoreGpmMessage::class);
        $store->shouldReceive('handle')->once()->andThrow(new RuntimeException('Storage unavailable'));
        $this->instance(StoreGpmMessage::class, $store);
        try {
            $this->artisan('dx:consume-gpm')->run();
            $this->fail('Expected consumption to stop');
        } catch (RuntimeException $e) {
            $this->assertSame('Storage unavailable', $e->getMessage());
        }
        $this->assertCount(0, $consumer->acknowledged);
        $this->assertCount(1, $consumer->messages);
    }

    public function test_ack_failure_leaves_a_recoverable_receipt_and_stops_consumption(): void
    {
        config(['dx.consume' => true, 'dx.gpm.consume' => true]);
        $consumer = new class([$this->message(), $this->message(null, 11)]) extends TestConsumer {
            public function acknowledge($message): void { throw new RuntimeException('Ack failed'); }
        };
        $this->instance('dx.gpm.consumer', $consumer);
        try {
            $this->artisan('dx:consume-gpm')->run();
            $this->fail('Expected consumption to stop');
        } catch (RuntimeException $e) {
            $this->assertSame('Ack failed', $e->getMessage());
        }
        $this->assertCount(1, $consumer->messages);
        $stored = IncomingStreamMessage::where('source', 'gpm')->sole();
        $this->assertSame('pending', $stored->processing_state);
        $this->assertSame(0, $stored->processing_attempts);
    }

    public function test_conflicting_transport_delivery_keeps_original_bytes(): void
    {
        $store = app(StoreGpmMessage::class);
        $original = $this->message();
        $stored = $store->handle($original);
        try {
            $store->handle($this->message('{"event_type":"changed"}'));
            $this->fail('Expected transport conflict');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Conflicting payload', $e->getMessage());
        }
        $this->assertSame($original->payload, base64_decode($stored->fresh()->raw_payload_base64));
        $this->assertSame(1, IncomingStreamMessage::where('source', 'gpm')->count());
    }

    public function test_invalid_payload_retry_remains_failed_and_increments_attempts(): void
    {
        $this->consume([$this->message('{broken')]);
        $stored = IncomingStreamMessage::where('source', 'gpm')->sole();
        $this->artisan('dx:retry-gpm', ['ids' => [$stored->id]])->assertFailed();
        $this->assertSame(2, $stored->fresh()->processing_attempts);
        $this->assertSame('failed', $stored->fresh()->processing_state);
    }

    public function test_empty_and_large_lists_are_deferred_and_invalid_approval_dates_fail(): void
    {
        $empty = $this->payload();
        $empty['data']['scope']['genes'] = [];
        $large = $this->payload();
        $large['data']['date_approved'] = '2026-11-24T05:00:00Z';
        $large['data']['scope']['genes'] = array_map(
            fn ($id) => ['hgnc_id' => $id, 'gene_symbol' => 'GENE'.$id], range(1, 367),
        );
        $invalid = $this->payload();
        $invalid['data']['date_approved'] = '2026-02-30T05:00:00Z';
        $this->consume([$this->message($empty, 1), $this->message($large, 2), $this->message($invalid, 3)]);
        $states = IncomingStreamMessage::where('source', 'gpm')->orderBy('offset')->pluck('processing_state')->all();
        $this->assertSame(['pending', 'pending', 'failed'], $states);
    }

    public function test_canonical_approval_claim_is_database_unique(): void
    {
        $this->consume([$this->message()]);
        $canonical = IncomingStreamMessage::where('source', 'gpm')->sole();
        $other = app(StoreGpmMessage::class)->handle($this->message(null, 11));
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        \Illuminate\Support\Facades\DB::transaction(function () use ($other, $canonical) {
            $other->update(['canonical_approval_key' => $canonical->canonical_approval_key]);
        });
    }

    public function test_gpm_schedule_is_opt_in_and_preserves_existing_consumers(): void
    {
        config(['dx.consume' => true]);
        foreach ([false, true] as $enabled) {
            config(['dx.gpm.consume' => $enabled]);
            $schedule = new \Illuminate\Console\Scheduling\Schedule();
            $kernel = app(\Illuminate\Contracts\Console\Kernel::class);
            $this->invokeMethod($kernel, 'schedule', [$schedule]);
            $events = collect($schedule->events());
            $this->assertCount(1, $events->filter(fn ($event) => str_contains($event->command ?? '', 'gci:consume')));
            $this->assertCount(1, $events->filter(fn ($event) => str_contains($event->command ?? '', 'dx:consume-mondo')));
            $gpm = $events->filter(fn ($event) => str_contains($event->command ?? '', 'dx:consume-gpm'));
            $this->assertCount($enabled ? 1 : 0, $gpm);
            if ($enabled) {
                $this->assertTrue($gpm->first()->withoutOverlapping);
            }
        }
    }

    public function test_limited_kafka_consumption_stops_on_idle_without_storing_or_acknowledging_it(): void
    {
        // Sentinel when the native extension is absent; no broker is instantiated.
        if (!defined('RD_KAFKA_RESP_ERR__TIMED_OUT')) {
            define('RD_KAFKA_RESP_ERR__TIMED_OUT', -185);
        }
        config(['dx.consume' => true, 'dx.gpm.consume' => true]);
        $engine = new class($this->message()) {
            public array $committed = [];
            private array $messages;
            public function __construct($message) {
                $this->messages = [$message, (object) ['err' => RD_KAFKA_RESP_ERR__TIMED_OUT]];
            }
            public function subscribe($topics): void {}
            public function consume($timeout) { return array_shift($this->messages); }
            public function commit($message): void { $this->committed[] = $message; }
        };
        $consumer = new class($engine) extends \App\DataExchange\Kafka\KafkaConsumer {
            public function __construct($engine) { $this->kafkaConsumer = $engine; }
        };
        $this->instance('dx.gpm.consumer', $consumer);
        $this->artisan('dx:consume-gpm', ['--limit' => 10])->assertSuccessful();
        $this->assertCount(1, $engine->committed);
        $this->assertSame(1, IncomingStreamMessage::where('source', 'gpm')->count());
    }
}
