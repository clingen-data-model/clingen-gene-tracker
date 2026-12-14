<?php

namespace Tests\Feature\End2End\Dx;

use App\{Affiliation, Curation, ExpertPanel, Gene, IncomingStreamMessage, StreamMessage};
use App\DataExchange\Actions\{ImportApprovedGcepGenes, RouteGpmMessage, StoreGpmMessage};
use App\DataExchange\Contracts\MessagePusher;
use App\DataExchange\MessageFactories\{MessageFactoryInterface, PrecurationV1MessageFactory};
use App\DataExchange\Testing\TestConsumer;
use App\Services\CurationCreator;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class GcepImportTest extends TestCase
{
    protected $fakeCurationSavedEvent = false;
    private ExpertPanel $panel;
    private Affiliation $affiliation;
    private Gene $gene;
    private int $offset = 100;

    public function setUp(): void
    {
        parent::setUp();
        $parent = factory(Affiliation::class)->create(['clingen_id' => 9900400, 'affiliation_type_id' => 1]);
        $this->affiliation = factory(Affiliation::class)->create(['clingen_id' => 9900401, 'parent_id' => $parent->id, 'affiliation_type_id' => 3]);
        $this->panel = factory(ExpertPanel::class)->create(['affiliation_id' => $this->affiliation->id]);
        $this->gene = factory(Gene::class)->create(['hgnc_id' => 990001, 'gene_symbol' => 'GPMGENEA', 'previous_symbols' => ['GPMOLD']]);
    }

    private function payload(): array
    {
        return [
            'event_type' => 'gcep_final_approval', 'schema_version' => '2.0.2',
            'data' => [
                'date_approved' => '2026-11-23T05:00:00.000000Z',
                'group' => ['uuid' => '80a5764f-2ba6-41c6-814f-0a230442f943', 'affiliation_id' => '9900401', 'type' => 'gcep', 'status' => 'applying'],
                'scope' => ['genes' => [['hgnc_id' => 990001, 'gene_symbol' => 'GPMGENEA']]],
            ],
        ];
    }

    private function receipt(?array $payload = null): IncomingStreamMessage
    {
        $message = (object) [
            'topic_name' => config('dx.topics.incoming.gpm-general-events'),
            'partition' => 0, 'offset' => $this->offset++, 'err' => 0,
            'payload' => json_encode($payload ?? $this->payload()),
        ];
        $stored = app(StoreGpmMessage::class)->handle($message);
        return app(RouteGpmMessage::class)->handle($stored->id);
    }

    private function import(?array $payload = null): IncomingStreamMessage
    {
        return app(ImportApprovedGcepGenes::class)->handle($this->receipt($payload)->id);
    }

    public function test_import_resolves_external_affiliation_and_initializes_approval_dates(): void
    {
        $message = $this->import();
        $this->assertSame('processed', $message->processing_state, $message->processing_error ?? '');
        $this->assertNotNull($message->processed_at);
        $result = $message->processing_result;
        $this->assertSame($this->panel->id, $result['expert_panel_id']);
        $this->assertSame(1, $result['curations_created']);
        $curation = Curation::findOrFail($result['created_curation_ids'][0]);
        $this->assertEquals(990001, $curation->hgnc_id);
        $this->assertSame('GPMGENEA', $curation->gene_symbol);
        foreach (['curator_id', 'mondo_id', 'moi_id', 'curation_type_id'] as $field) $this->assertNull($curation->$field);
        $this->assertDatabaseHas('curation_curation_status', ['curation_id' => $curation->id, 'curation_status_id' => 1, 'status_date' => '2026-11-23 00:00:00']);
        $this->assertDatabaseHas('curation_expert_panel', ['curation_id' => $curation->id, 'expert_panel_id' => $this->panel->id, 'start_date' => '2026-11-23', 'end_date' => null]);
        $this->assertSame('2026-11-23T00:00:00-05:00', $result['approval_date']);
    }

    public function test_unknown_ambiguous_parent_and_deleted_affiliations_fail_without_creation(): void
    {
        $payload = $this->payload();
        foreach (['99999999', '9900400'] as $id) {
            $payload['data']['group']['affiliation_id'] = $id;
            $payload['data']['date_approved'] = $id === '9900400' ? '2026-11-24T05:00:00Z' : '2026-11-25T05:00:00Z';
            $this->assertSame('failed', $this->import($payload)->processing_state);
        }
        $second = factory(ExpertPanel::class)->create(['affiliation_id' => $this->affiliation->id]);
        $message = $this->import();
        $this->assertStringContainsString('matches 2 Expert Panels', $message->processing_error);
        $second->delete();
        $this->affiliation->delete();
        $this->assertSame('failed', app(ImportApprovedGcepGenes::class)->handle($message->id, true)->processing_state);
        $this->assertSame(0, $this->panel->curations()->count());
    }

    public function test_historical_symbols_and_repeated_hgnc_ids_are_validated_then_deduplicated(): void
    {
        $payload = $this->payload();
        $payload['data']['scope']['genes'][] = ['hgnc_id' => 'HGNC:990001', 'gene_symbol' => 'GPMOLD'];
        $message = $this->import($payload);
        $this->assertSame('processed', $message->processing_state);
        $this->assertSame(2, $message->processing_result['genes_received']);
        $this->assertSame(1, $message->processing_result['genes_distinct']);
        $this->assertSame(1, $message->processing_result['curations_created']);
        $this->assertCount(1, $message->processing_result['warnings']);
        $this->assertSame('GPMGENEA', $this->panel->curations()->sole()->gene_symbol);
    }

    public function test_conflicting_identity_in_a_repeated_gene_is_not_hidden_by_deduplication(): void
    {
        factory(Gene::class)->create(['hgnc_id' => 990002, 'gene_symbol' => 'OTHERGENE']);
        $payload = $this->payload();
        $payload['data']['scope']['genes'][] = ['hgnc_id' => 990001, 'gene_symbol' => 'OTHERGENE'];
        $message = $this->import($payload);
        $this->assertSame('failed', $message->processing_state);
        $this->assertStringContainsString('conflicts', $message->processing_error);
        $this->assertSame(0, $this->panel->curations()->count());
    }

    public function test_unknown_withdrawn_deleted_and_unrecognized_symbols_fail_whole_import(): void
    {
        $payload = $this->payload();
        $payload['data']['scope']['genes'][] = ['hgnc_id' => 990002, 'gene_symbol' => 'GPMGENEB'];
        $message = $this->import($payload);
        $this->assertSame('failed', $message->processing_state);
        $this->assertSame(0, $this->panel->curations()->count());
        $gene = factory(Gene::class)->create(['hgnc_id' => 990002, 'gene_symbol' => 'GPMGENEB', 'hgnc_status' => 'Entry Withdrawn']);
        $this->assertSame('failed', app(ImportApprovedGcepGenes::class)->handle($message->id, true)->processing_state);
        $gene->update(['hgnc_status' => 'Approved']);
        $gene->delete();
        $this->assertSame('failed', app(ImportApprovedGcepGenes::class)->handle($message->id, true)->processing_state);
        $gene->restore();
        $gene->update(['gene_symbol' => 'UNRECOGNIZED']);
        $this->assertSame('failed', app(ImportApprovedGcepGenes::class)->handle($message->id, true)->processing_state);
        $gene->update(['gene_symbol' => 'GPMGENEB']);
        $this->artisan('dx:retry-gpm', ['ids' => [$message->id], '--import' => true])->assertSuccessful();
        $this->assertSame('processed', $message->fresh()->processing_state);
        $this->assertSame(2, $this->panel->curations()->count());
    }

    public function test_existing_curations_and_all_their_related_records_are_preserved(): void
    {
        $curation = app(CurationCreator::class)->create($this->panel, $this->gene, '2020-01-01', attributes: ['curation_notes' => 'Keep this', 'pmids' => [1234]], statusDates: [4 => '2020-02-01']);
        \App\Jobs\Curations\SetOwner::initialize($curation);
        $tables = ['curations', 'curation_curation_status', 'curation_expert_panel', 'curation_phenotype', 'curation_rationale'];
        $before = [];
        foreach ($tables as $table) $before[$table] = DB::table($table)->where($table === 'curations' ? 'id' : 'curation_id', $curation->id)->get()->toJson();
        $message = $this->import();
        $this->assertSame('processed', $message->processing_state);
        $this->assertSame([$curation->id], $message->processing_result['skipped_curation_ids']);
        $this->assertSame(0, $message->processing_result['curations_created']);
        foreach ($tables as $table) $this->assertSame($before[$table], DB::table($table)->where($table === 'curations' ? 'id' : 'curation_id', $curation->id)->get()->toJson());
    }

    public function test_current_curation_owned_only_by_another_panel_allows_separate_creation(): void
    {
        $other = factory(ExpertPanel::class)->create();
        $curation = factory(Curation::class)->create(['expert_panel_id' => $other->id, 'gene_symbol' => $this->gene->gene_symbol]);
        $message = $this->import();
        $this->assertSame('processed', $message->processing_state);
        $this->assertSame(1, $message->processing_result['curations_created']);
        $this->assertEquals($other->id, $curation->fresh()->expert_panel_id);
    }

    public function test_multiple_current_curations_are_all_preserved_for_one_gene(): void
    {
        $first = app(CurationCreator::class)->create($this->panel, $this->gene, '2020-01-01');
        $second = app(CurationCreator::class)->create($this->panel, $this->gene, '2021-01-01');
        $message = $this->import();
        $this->assertSame('processed', $message->processing_state);
        $this->assertSame(0, $message->processing_result['curations_created']);
        $this->assertSame(1, $message->processing_result['genes_skipped']);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $message->processing_result['skipped_curation_ids']);
        $this->assertSame(2, $this->panel->curations()->count());
    }

    public function test_archived_deleted_and_formerly_owned_curations_require_review(): void
    {
        $curation = factory(Curation::class)->create(['expert_panel_id' => $this->panel->id, 'gene_symbol' => $this->gene->gene_symbol, 'archived_at' => now()]);
        $message = $this->import();
        $this->assertSame('archived', $message->processing_result['review_required'][0]['reason']);
        $curation->delete();
        $message = app(ImportApprovedGcepGenes::class)->handle($message->id, true);
        $this->assertSame('deleted', $message->processing_result['review_required'][0]['reason']);
        $curation->restore();
        $curation->update(['archived_at' => null]);
        $other = factory(ExpertPanel::class)->create();
        \Illuminate\Support\Facades\Mail::fake();
        \App\Jobs\Curations\SetOwner::dispatchSync($curation, $other->id, '2026-12-01', '2026-12-01');
        $message = app(ImportApprovedGcepGenes::class)->handle($message->id, true);
        $this->assertSame('formerly_owned', $message->processing_result['review_required'][0]['reason']);
        $this->assertSame('failed', $message->processing_state);
        $this->assertSame(0, $this->panel->curations()->count());
    }

    public function test_empty_list_is_a_recorded_noop_but_missing_or_malformed_lists_fail(): void
    {
        $payload = $this->payload();
        $payload['data']['scope']['genes'] = [];
        $message = $this->import($payload);
        $this->assertSame('processed', $message->processing_state);
        $this->assertSame('empty_approved_list', $message->processing_result['reason']);
        unset($payload['data']['scope']['genes']);
        $this->assertSame('failed', $this->receipt($payload)->processing_state);
        $payload['data']['scope']['genes'] = 'not a list';
        $this->assertSame('failed', $this->receipt($payload)->processing_state);
    }

    public function test_matching_legacy_symbol_without_hgnc_identity_requires_review(): void
    {
        $curation = factory(Curation::class)->create(['expert_panel_id' => $this->panel->id, 'gene_symbol' => $this->gene->gene_symbol]);
        DB::table('curations')->where('id', $curation->id)->update(['hgnc_id' => null]);
        $message = $this->import();
        $this->assertSame('failed', $message->processing_state);
        $this->assertSame('missing_hgnc_identity', $message->processing_result['review_required'][0]['reason']);
        $this->assertSame(1, $this->panel->curations()->count());
        $this->assertNull($curation->fresh()->hgnc_id);
    }

    public function test_success_replay_and_republished_events_never_create_more_curations(): void
    {
        $message = $this->import();
        $before = $message->fresh()->getAttributes();
        $this->assertSame($before, app(ImportApprovedGcepGenes::class)->handle($message->id, true)->getAttributes());
        $copy = $this->receipt();
        $this->assertSame('ignored', $copy->processing_state);
        $this->assertSame('ignored', app(ImportApprovedGcepGenes::class)->handle($copy->id)->processing_state);
        $this->assertSame(1, $this->panel->curations()->count());
    }

    public function test_conflict_after_success_preserves_original_result_and_committed_curations(): void
    {
        $message = $this->import();
        $before = $message->fresh()->getAttributes();
        $payload = $this->payload();
        $payload['data']['scope']['genes'] = [];
        $conflict = $this->receipt($payload);
        $this->assertSame('failed', $conflict->processing_state);
        $this->assertSame('approval_conflict', $conflict->processing_result['reason']);
        $this->assertSame($before, $message->fresh()->getAttributes());
        $this->assertSame(1, $this->panel->curations()->count());
    }

    public function test_conflict_before_import_blocks_canonical_approval(): void
    {
        $original = $this->receipt();
        $payload = $this->payload();
        $payload['data']['scope']['genes'] = [];
        $this->receipt($payload);
        $result = app(ImportApprovedGcepGenes::class)->handle($original->id, true);
        $this->assertSame('failed', $result->processing_state);
        $this->assertSame(0, $this->panel->curations()->count());
    }

    public function test_unexpected_failure_after_creation_rolls_back_and_can_be_retried(): void
    {
        $gene = factory(Gene::class)->create(['hgnc_id' => 990002, 'gene_symbol' => 'GPMGENEB']);
        $payload = $this->payload();
        $payload['data']['scope']['genes'][] = ['hgnc_id' => $gene->hgnc_id, 'gene_symbol' => $gene->gene_symbol];
        $receipt = $this->receipt($payload);
        $real = new CurationCreator();
        $calls = 0;
        $creator = Mockery::mock(CurationCreator::class);
        $creator->shouldReceive('create')->andReturnUsing(function (...$args) use ($real, &$calls) {
            if (++$calls === 2) throw new RuntimeException('Injected second-gene failure');
            return $real->create(...$args);
        });
        $this->instance(CurationCreator::class, $creator);
        $before = StreamMessage::count();
        $result = app(ImportApprovedGcepGenes::class)->handle($receipt->id);
        $this->assertSame('failed', $result->processing_state);
        $this->assertSame([], $result->processing_result['created_curation_ids']);
        $this->assertSame(0, $this->panel->curations()->count());
        $this->assertSame($before, StreamMessage::count());
        $this->assertFalse((bool) config('app.bulk_uploading'));
        $this->instance(CurationCreator::class, $real);
        $this->assertSame('processed', app(ImportApprovedGcepGenes::class)->handle($receipt->id, true)->processing_state);
    }

    public function test_outbound_payload_is_complete_and_delivery_waits_for_outer_commit(): void
    {
        $sent = [];
        $pusher = Mockery::mock(MessagePusher::class);
        $pusher->shouldReceive('topic');
        $pusher->shouldReceive('push')->andReturnUsing(function ($json) use (&$sent) { $sent[] = json_decode($json, true); });
        $this->instance(MessagePusher::class, $pusher);
        DB::transaction(function () use (&$sent) {
            $message = $this->import();
            $this->assertSame('processed', $message->processing_state);
            $this->assertSame([], $sent);
            $outbound = StreamMessage::where('message->data->id', $message->processing_result['created_curation_ids'][0])->sole();
            $this->assertNull($outbound->sent_at);
            $this->assertSame('2026-11-23T05:00:00.000000Z', $outbound->message['data']['status']['effective_date']);
        });
        $this->assertCount(1, $sent);
        $this->assertSame('created', $sent[0]['event_type']);
    }

    public function test_outbox_failure_rolls_back_curations_ownership_messages_and_success_state(): void
    {
        $payload = $this->payload();
        factory(Gene::class)->create(['hgnc_id' => 990002, 'gene_symbol' => 'GPMGENEB']);
        $payload['data']['scope']['genes'][] = ['hgnc_id' => 990002, 'gene_symbol' => 'GPMGENEB'];
        $real = new PrecurationV1MessageFactory();
        $count = 0;
        $factory = Mockery::mock(MessageFactoryInterface::class);
        $factory->shouldReceive('make')->andReturnUsing(function (...$args) use ($real, &$count) {
            if (++$count === 2) throw new RuntimeException('Injected outbox failure');
            return $real->make(...$args);
        });
        $this->instance(MessageFactoryInterface::class, $factory);
        $pusher = Mockery::mock(MessagePusher::class);
        $pusher->shouldNotReceive('push');
        $this->instance(MessagePusher::class, $pusher);
        $before = StreamMessage::count();
        $ownership = DB::table('curation_expert_panel')->count();
        $result = $this->import($payload);
        $this->assertSame(2, $count);
        $this->assertSame('failed', $result->processing_state);
        $this->assertNull($result->processed_at);
        $this->assertSame($before, StreamMessage::count());
        $this->assertSame($ownership, DB::table('curation_expert_panel')->count());
        $this->assertSame(0, $this->panel->curations()->count());
    }

    public function test_delivery_failure_keeps_success_and_unsent_messages_are_recoverable(): void
    {
        $pusher = Mockery::mock(MessagePusher::class);
        $pusher->shouldReceive('topic');
        $pusher->shouldReceive('push')->andThrow(new RuntimeException('Delivery unavailable'));
        $this->instance(MessagePusher::class, $pusher);
        $message = $this->import();
        $this->assertSame('processed', $message->fresh()->processing_state);
        $outbound = StreamMessage::where('message->data->id', $message->processing_result['created_curation_ids'][0])->sole();
        $this->assertNull($outbound->sent_at);
        $recovered = Mockery::mock(MessagePusher::class)->shouldIgnoreMissing();
        $this->instance(MessagePusher::class, $recovered);
        $this->artisan('dx:push-pending')->assertSuccessful();
        $this->assertNotNull($outbound->fresh()->sent_at);
    }

    public function test_live_import_gate_does_not_activate_a_previously_deferred_receipt(): void
    {
        $existing = $this->receipt();
        config(['dx.consume' => true, 'dx.gpm.consume' => true, 'dx.gpm.import' => true]);
        $consumer = new TestConsumer([(object) [
            'topic_name' => $existing->topic, 'partition' => $existing->partition, 'offset' => $existing->offset,
            'err' => 0, 'payload' => base64_decode($existing->raw_payload_base64),
        ]]);
        $this->instance('dx.gpm.consumer', $consumer);
        $this->artisan('dx:consume-gpm')->assertSuccessful();
        $this->assertSame('pending', $existing->fresh()->processing_state);
        $this->assertSame(0, $this->panel->curations()->count());
        $this->artisan('dx:retry-gpm', ['ids' => [$existing->id], '--import' => true])->assertSuccessful();
        $this->assertSame('processed', $existing->fresh()->processing_state);
    }

    public function test_large_sanitized_367_gene_list_has_no_excel_limit(): void
    {
        $payload = json_decode(file_get_contents(base_path('tests/files/gpm/approval-367.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ($payload['data']['scope']['genes'] as $gene) factory(Gene::class)->create($gene);
        $before = StreamMessage::count();
        $started = hrtime(true);
        $message = $this->import($payload);
        $elapsed = (hrtime(true) - $started) / 1e9;
        $this->assertSame('processed', $message->processing_state, $message->processing_error ?? '');
        $this->assertSame(367, $message->processing_result['curations_created']);
        $this->assertSame(367, $this->panel->curations()->count());
        $ids = $message->processing_result['created_curation_ids'];
        $this->assertSame(367, DB::table('curation_curation_status')->whereIn('curation_id', $ids)->where('status_date', '2026-11-23 00:00:00')->count());
        $this->assertSame(367, DB::table('curation_expert_panel')->whereIn('curation_id', $ids)->where('start_date', '2026-11-23')->count());
        $this->assertGreaterThanOrEqual(367, StreamMessage::count() - $before);
        $this->assertSame(367, StreamMessage::whereIn('message->data->id', $ids)->where('message->event_type', 'created')->count());
        fwrite(STDOUT, sprintf("\n367-gene import: %.3fs (local test DB, mocked delivery)\n", $elapsed));
    }

    public function test_enabled_live_import_processes_a_new_receipt(): void
    {
        config(['dx.consume' => true, 'dx.gpm.consume' => true, 'dx.gpm.import' => true]);
        $this->instance('dx.gpm.consumer', new TestConsumer([(object) [
            'topic_name' => config('dx.topics.incoming.gpm-general-events'), 'partition' => 0,
            'offset' => $this->offset++, 'err' => 0, 'payload' => json_encode($this->payload()),
        ]]));
        $this->artisan('dx:consume-gpm')->assertSuccessful();
        $this->assertSame(1, $this->panel->curations()->count());
    }

    public function test_explicit_offset_is_converted_to_gt_timezone_before_date_storage(): void
    {
        $payload = $this->payload();
        $payload['data']['date_approved'] = '2026-11-23T01:30:00+02:00';
        $message = $this->import($payload);
        $id = $message->processing_result['created_curation_ids'][0];
        $this->assertDatabaseHas('curation_curation_status', ['curation_id' => $id, 'status_date' => '2026-11-22 18:30:00']);
        $this->assertDatabaseHas('curation_expert_panel', ['curation_id' => $id, 'start_date' => '2026-11-22']);
    }

    public function test_import_locks_receipt_and_panel_before_rechecking_curations(): void
    {
        $receipt = $this->receipt();
        DB::enableQueryLog();
        DB::flushQueryLog();
        app(ImportApprovedGcepGenes::class)->handle($receipt->id);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        $locks = array_values(array_filter($queries, fn ($sql) => str_contains($sql, 'for update')));
        $this->assertStringContainsString('incoming_stream_messages', $locks[0]);
        $panel = array_find_key($locks, fn ($sql) => str_contains($sql, 'expert_panels'));
        $curations = array_find_key($locks, fn ($sql) => str_contains($sql, '`curations`'));
        $this->assertNotNull($panel);
        $this->assertNotNull($curations);
        $this->assertLessThan($curations, $panel);
    }

    public function test_manual_creator_holds_shared_panel_lock_before_creating_a_row(): void
    {
        // Commit only an isolated fixture through the probe connection. A panel
        // inserted in the test transaction would already be locked by insertion.
        config(['database.connections.gpm_lock_probe' => config('database.connections.'.DB::getDefaultConnection())]);
        $probe = DB::connection('gpm_lock_probe');
        $probe->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $panelId = $probe->table('expert_panels')->where('name', 'GPM concurrency probe')->value('id')
            ?? $probe->table('expert_panels')->insertGetId(['name' => 'GPM concurrency probe', 'created_at' => now(), 'updated_at' => now()]);
        $panel = new ExpertPanel();
        $panel->id = $panelId;
        $this->assertNotNull($probe->table('expert_panels')->find($panel->id));
        $checked = false;
        \Illuminate\Support\Facades\Event::listen(\App\Events\Curation\Saving::class, function () use ($panel, $probe, &$checked) {
            try {
                $probe->transaction(fn () => $probe->table('expert_panels')->where('id', $panel->id)->lockForUpdate()->first());
                $this->fail('Competing session acquired the panel lock during creation.');
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertEquals(1205, $e->errorInfo[1]);
                $checked = true;
            }
            throw new RuntimeException('Lock probe complete');
        });
        try {
            try {
                app(CurationCreator::class)->create($panel, $this->gene);
            } catch (RuntimeException $e) {
                $this->assertSame('Lock probe complete', $e->getMessage());
            }
            $this->assertTrue($checked);
        } finally {
            // Release the test transaction's locks before deleting its isolated
            // committed fixture. All test writes still roll back normally.
            while (DB::transactionLevel() > 0) DB::rollBack();
            $probe->table('expert_panels')->where('id', $panelId)->delete();
            DB::purge('gpm_lock_probe');
        }
    }
}
