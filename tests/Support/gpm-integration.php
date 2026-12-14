<?php

/**
 * Opt-in MySQL/process verification, never loaded by the normal PHPUnit suite.
 * php tests/Support/gpm-integration.php concurrency|recovery|queue|performance|migration
 * Requires the existing local genetracker-test DB, including Phase 3 migration.
 * No broker, database reset, production configuration, or external delivery.
 */
use App\{Curation, IncomingStreamMessage, StreamMessage};
use App\DataExchange\Actions\{StoreGpmMessage, RouteGpmMessage, ImportApprovedGcepGenes};
use App\DataExchange\Contracts\MessagePusher;
use App\DataExchange\Testing\TestConsumer;
use Illuminate\Support\Facades\{DB, Schema, Artisan, Event};
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'testing', 'QUEUE_DRIVER' => 'sync',
    'CACHE_DRIVER' => 'array', 'LOG_CHANNEL' => 'test', 'DX_ENABLE_PUSH' => 'false',
    'DX_CONSUME_GPM' => 'false', 'DX_IMPORT_GPM' => 'false', 'RECORD_COMMAND_RESOURCE_USAGE' => 'false'] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(function (Throwable $error) {
    fwrite(STDERR, get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
if (!app()->environment('testing') || DB::getDefaultConnection() !== 'testing'
    || !in_array(config('database.connections.testing.host'), ['localhost', '127.0.0.1', '::1'], true)
    || DB::connection()->getDatabaseName() !== 'genetracker-test') {
    throw new RuntimeException('Refusing: requires testing connection to local genetracker-test.');
}
DB::select('SELECT 1');
config(['dx.consume' => true, 'dx.gpm.consume' => true, 'dx.gpm.import' => true, 'queue.default' => 'sync']);

function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function until(callable $condition, string $message, float $seconds = 20): void {
    $deadline = microtime(true) + $seconds;
    do {
        if ($condition()) return;
        usleep(20000); // Poll a specific process/database barrier, not a timing assertion.
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Timed out: '.$message);
}
function transport(array $context, array $payload, int $offset): object {
    return (object) ['topic_name' => $context['topic'], 'partition' => 0, 'offset' => $offset,
        'err' => 0, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR)];
}
function bindDelivery(array $context): void {
    config(['dx.topics.incoming.gpm-general-events' => $context['topic'],
        'dx.topics.outgoing.precuration-events' => $context['topic'].'-out']);
    app()->instance(MessagePusher::class, new class($context['audit']) implements MessagePusher {
        public function __construct(private string $path) {}
        public function topic(string $topic) {}
        public function push(string $message, $uuid = null) {
            $data = json_decode($message, true);
            file_put_contents($this->path, json_encode(['event' => $data['event_type'], 'id' => $data['data']['id']])."\n", FILE_APPEND | LOCK_EX);
        }
    });
}
function configureQueue(array $context): void {
    config(['queue.default' => 'database', 'queue.connections.database.table' => $context['jobs'],
        'queue.connections.database.queue' => $context['topic'], 'queue.connections.database.retry_after' => 60]);
}

// Every worker bootstraps independently; all parameters are synthetic fixture data.
if (($argv[1] ?? '') === 'worker') {
    $c = json_decode(base64_decode($argv[2]), true, 512, JSON_THROW_ON_ERROR);
    bindDelivery($c);
    if (!empty($c['queue'])) configureQueue($c);
    file_put_contents($c['signal'].'.ready', (string) DB::selectOne('SELECT CONNECTION_ID() AS id')->id);
    if (!empty($c['start'])) until(fn () => is_file($c['start']), 'start barrier');
    if (!empty($c['hold'])) {
        $held = false;
        DB::listen(function ($query) use ($c, &$held) {
            if (!$held && str_contains($query->sql, '`expert_panels`') && str_contains($query->sql, 'for update')) {
                $held = true;
                file_put_contents($c['signal'].'.locked', '1');
                until(fn () => is_file($c['signal'].'.release'), 'panel release', 60);
            }
        });
    }
    if ($c['mode'] === 'work-queue') {
        exit(Artisan::call('queue:work', ['connection' => 'database', '--queue' => $c['topic'],
            '--stop-when-empty' => true, '--tries' => 1, '--timeout' => 20, '--max-time' => 20]));
    }
    if (in_array($c['mode'], ['commit-crash', 'delivery-crash'])) {
        app()->instance(MessagePusher::class, new class($c) implements MessagePusher {
            public function __construct(private array $context) {}
            public function topic(string $topic) {
                check(DB::transactionLevel() === 0, 'Delivery before commit');
                if ($this->context['mode'] === 'commit-crash') exit(72);
            }
            public function push(string $message, $uuid = null) {
                $data = json_decode($message, true);
                file_put_contents($this->context['audit'], json_encode(['event' => $data['event_type'], 'id' => $data['data']['id']])."\n", FILE_APPEND | LOCK_EX);
                exit(78); // Receiver accepted it, but sent_at has not been saved.
            }
        });
        app(ImportApprovedGcepGenes::class)->handle($c['id']);
    } elseif ($c['mode'] === 'creation-crash') {
        Event::listen(App\Events\Curation\Created::class, fn () => exit(73));
        app(ImportApprovedGcepGenes::class)->handle($c['id']);
    } elseif ($c['mode'] === 'manual') {
        app(App\Services\BulkCurationProcessor::class)->processWithDuplicates($c['sheet'], $c['panel']);
    } elseif ($c['mode'] === 'manual-check') {
        try {
            app(App\Services\BulkCurationProcessor::class)->processFile($c['sheet'], $c['panel']);
            throw new RuntimeException('Unconfirmed manual duplicate was accepted');
        } catch (App\Exceptions\DuplicateBulkCurationException $expected) {
            // Existing UI confirmation behavior is preserved after waiting for import.
        }
    } elseif ($c['mode'] === 'import') {
        $message = app(ImportApprovedGcepGenes::class)->handle($c['id'], true);
        check($message->processing_state === 'processed', 'Import failed: '.$message->processing_error);
    } else {
        if ($c['mode'] === 'before-store') Event::listen('eloquent.creating: '.IncomingStreamMessage::class, fn () => exit(77));
        if ($c['mode'] === 'after-ack') app()->bind(RouteGpmMessage::class, fn () => new class(new App\DataExchange\Actions\GpmApprovalIdentity()) extends RouteGpmMessage {
            public function handle(int $id, bool $retryFailed = false): IncomingStreamMessage { exit(75); }
        });
        if ($c['mode'] === 'after-route') app()->bind(ImportApprovedGcepGenes::class, fn () => new class extends ImportApprovedGcepGenes {
            public function __construct() {}
            public function handle(int $id, bool $retryFailed = false): IncomingStreamMessage { exit(76); }
        });
        $consumer = new class([transport($c, $c['payload'], $c['offset'])], $c) extends TestConsumer {
            public function __construct(array $messages, private array $context) { parent::__construct($messages); }
            public function acknowledge($message): void {
                config(['database.connections.gpm_durable_probe' => config('database.connections.testing')]);
                $count = DB::connection('gpm_durable_probe')->table('incoming_stream_messages')
                    ->where('topic', $this->context['topic'])->where('offset', $this->context['offset'])->count();
                check($count === 1, 'Acknowledgment before durable receipt');
                if ($this->context['mode'] === 'before-ack') exit(74);
                file_put_contents($this->context['signal'].'.ack', '1');
                parent::acknowledge($message);
            }
        };
        app()->instance('dx.gpm.consumer', $consumer);
        check(Artisan::call('dx:consume-gpm') === 0, 'Consume command failed');
    }
    file_put_contents($c['signal'].'.done', '1');
    exit(0);
}

$mode = $argv[1] ?? '';
check(in_array($mode, ['concurrency', 'recovery', 'queue', 'performance', 'migration']), 'Choose concurrency, recovery, queue, performance, or migration.');
if (!is_dir(base_path('.phpunit.cache'))) mkdir(base_path('.phpunit.cache'), 0777, true);
$mutex = fopen(base_path('.phpunit.cache/gpm-integration.lock'), 'c');
check(flock($mutex, LOCK_EX | LOCK_NB), 'Another integration harness is running.');
$run = bin2hex(random_bytes(6));
$dir = base_path('.phpunit.cache/gpm-'.$run);
mkdir($dir, 0777, true);
$context = ['topic' => 'gpm-local-'.$run, 'audit' => $dir.'/delivery.jsonl', 'jobs' => 'gpm_jobs_'.$run];
bindDelivery($context);
$processes = [];
$panels = [];
$affiliations = [];
$geneIds = [];
$seededGeneIds = [];
$offset = 0;
$sequence = 0;
function launch(array $arguments): array {
    global $context, $dir, $processes, $sequence;
    $args = array_merge($context, ['signal' => $dir.'/worker-'.++$sequence], $arguments);
    $process = new Process([PHP_BINARY, __FILE__, 'worker', base64_encode(json_encode($args))], base_path());
    $process->setTimeout(90);
    $process->start();
    $processes[] = $process;
    until(fn () => is_file($args['signal'].'.ready') || !$process->isRunning(), 'worker ready');
    check(is_file($args['signal'].'.ready'), 'Worker bootstrap: '.$process->getErrorOutput().$process->getOutput());
    return [$process, $args];
}
function finish(array $worker, int $expected = 0): void {
    [$process] = $worker;
    $code = $process->wait();
    check($code === $expected, 'Worker exit '.$code.': '.$process->getErrorOutput().$process->getOutput());
}
function payload(int $panelIndex = 0, int $size = 1, int $geneStart = 0): array {
    global $affiliations, $geneIds;
    return ['event_type' => 'gcep_final_approval', 'schema_version' => '2.0.2', 'data' => [
        'date_approved' => '2026-11-23T05:00:00Z', 'group' => ['uuid' => (string) Illuminate\Support\Str::uuid(),
            'affiliation_id' => (string) $affiliations[$panelIndex + 1]['external'], 'type' => 'gcep', 'status' => 'applying'],
        'scope' => ['genes' => array_map(fn ($id) => ['hgnc_id' => $id, 'gene_symbol' => 'GPMVERIFY'.$id], array_slice($geneIds, $geneStart, $size))]]];
}
function receipt(array $payload, bool $route = true): IncomingStreamMessage {
    global $context, $offset;
    $message = app(StoreGpmMessage::class)->handle(transport($context, $payload, ++$offset));
    return $route ? app(RouteGpmMessage::class)->handle($message->id) : $message;
}
function countCurations(): int {
    global $panels;
    return Curation::whereIn('expert_panel_id', $panels)->count();
}
function clearCurations(): void {
    global $panels, $context;
    $ids = DB::table('curations')->whereIn('expert_panel_id', $panels)->pluck('id');
    DB::table('curation_expert_panel')->whereIn('curation_id', $ids)->delete();
    DB::table('revisions')->where('revisionable_type', Curation::class)->whereIn('revisionable_id', $ids)->delete();
    DB::table('curations')->whereIn('id', $ids)->delete();
    DB::table('stream_messages')->where('topic', $context['topic'].'-out')->delete();
}

try {
    if ($mode === 'recovery') check(!DB::table('stream_messages')->whereNull('sent_at')->exists(), 'Recovery requires no unrelated pending outbound messages in the test DB.');
    // Reserved synthetic IDs; refuse collisions instead of modifying existing data.
    $geneIds = range(9100001, 9102000);
    check(!DB::table('genes')->whereIn('hgnc_id', $geneIds)->exists(), 'Synthetic HGNC IDs already exist; inspect prior harness cleanup.');
    for ($i = 0; $i < 3; $i++) {
        $external = 9800400 + $i;
        check(!DB::table('affiliations')->where('clingen_id', $external)->exists(), 'Synthetic affiliation already exists.');
        $id = DB::table('affiliations')->insertGetId(['name' => 'GPM local '.$run.' '.$i,
            'clingen_id' => $external, 'affiliation_type_id' => $i === 0 ? 1 : 3,
            'parent_id' => $i === 0 ? null : $affiliations[0]['id']]);
        $affiliations[] = ['id' => $id, 'external' => $external];
        if ($i > 0) $panels[] = DB::table('expert_panels')->insertGetId(['name' => 'GPM local '.$run.' '.$i, 'affiliation_id' => $id]);
    }
    foreach (array_chunk($geneIds, 200) as $chunk) {
        DB::table('genes')->insert(array_map(fn ($id) => [
            'hgnc_id' => $id, 'gene_symbol' => 'GPMVERIFY'.$id, 'hgnc_name' => 'Synthetic integration gene', 'hgnc_status' => 'Approved'], $chunk));
        array_push($seededGeneIds, ...$chunk);
    }
    file_put_contents($dir.'/fixtures.json', json_encode(compact('context', 'panels', 'affiliations', 'geneIds'), JSON_PRETTY_PRINT));
    $context['sheet'] = $dir.'/manual.xlsx';
    $writer = Box\Spout\Writer\Common\Creator\WriterEntityFactory::createXLSXWriter();
    $writer->openToFile($context['sheet']);
    $writer->getCurrentSheet()->setName('Curations');
    $writer->addRow(Box\Spout\Writer\Common\Creator\WriterEntityFactory::createRowFromArray(App\Services\BulkCurationProcessor::VALID_HEADER_ARRAY));
    $row = array_fill(0, count(App\Services\BulkCurationProcessor::VALID_HEADER_ARRAY), null);
    $row[0] = 'GPMVERIFY'.$geneIds[0];
    $writer->addRow(Box\Spout\Writer\Common\Creator\WriterEntityFactory::createRowFromArray($row));
    $writer->close();

    if ($mode === 'concurrency') {
        foreach (['same-transport', 'equivalent-offsets', 'same-receipt', 'same-panel', 'manual-first', 'import-first', 'import-first-unconfirmed', 'different-panels'] as $scenario) {
            clearCurations();
            $p = payload();
            if (in_array($scenario, ['same-transport', 'equivalent-offsets', 'different-panels'])) {
                $start = $dir.'/start-'.$scenario;
                $aOffset = ++$offset;
                $a = launch(['mode' => 'consume', 'payload' => $p, 'offset' => $aOffset, 'start' => $start]);
                $b = launch(['mode' => 'consume', 'payload' => $scenario === 'different-panels' ? payload(1) : $p,
                    'offset' => $scenario === 'same-transport' ? $aOffset : ++$offset, 'start' => $start]);
                touch($start);
                finish($a); finish($b);
                check(countCurations() === ($scenario === 'different-panels' ? 2 : 1), $scenario.' curation count');
                if ($scenario === 'same-transport') check(IncomingStreamMessage::where('topic', $context['topic'])->where('offset', $aOffset)->count() === 1, 'Duplicate transport rows');
            } else {
                $first = receipt($p);
                $second = $scenario === 'same-panel' ? receipt(payload()) : $first;
                $a = launch(['mode' => $scenario === 'manual-first' ? 'manual' : 'import', 'id' => $first->id,
                    'panel' => $panels[0], 'gene' => $geneIds[0], 'hold' => true]);
                until(fn () => is_file($a[1]['signal'].'.locked'), 'first worker holds panel');
                $b = launch(['mode' => $scenario === 'import-first' ? 'manual' : ($scenario === 'import-first-unconfirmed' ? 'manual-check' : 'import'), 'id' => $second->id,
                    'panel' => $panels[0], 'gene' => $geneIds[0]]);
                $thread = (int) file_get_contents($b[1]['signal'].'.ready');
                until(function () use ($thread, $b, $dir) {
                    check($b[0]->isRunning(), 'Contending worker exited: '.$b[0]->getOutput().$b[0]->getErrorOutput());
                    $wait = DB::selectOne('SELECT COUNT(*) AS n FROM performance_schema.data_lock_waits w JOIN performance_schema.threads t ON t.THREAD_ID = w.REQUESTING_THREAD_ID WHERE t.PROCESSLIST_ID = ?', [$thread]);
                    return $wait->n > 0;
                }, 'real MySQL lock wait', 45);
                check(!is_file($b[1]['signal'].'.done'), 'Contending worker finished while lock held');
                touch($a[1]['signal'].'.release');
                finish($a); finish($b);
                check(countCurations() === ($scenario === 'import-first' ? 2 : 1), $scenario.' curation count');
            }
            echo json_encode(['scenario' => $scenario, 'passed' => true, 'curations' => countCurations()])."\n";
        }
    }

    if ($mode === 'recovery') {
        foreach (['before-store' => 77, 'before-ack' => 74, 'after-ack' => 75, 'after-route' => 76, 'creation-crash' => 73, 'commit-crash' => 72, 'delivery-crash' => 78] as $scenario => $code) {
            clearCurations();
            $p = payload(0, 2);
            if (in_array($scenario, ['creation-crash', 'commit-crash', 'delivery-crash'])) {
                $message = receipt($p);
                $worker = launch(['mode' => $scenario, 'id' => $message->id]);
            } else {
                $currentOffset = ++$offset;
                $worker = launch(['mode' => $scenario, 'payload' => $p, 'offset' => $currentOffset]);
            }
            finish($worker, $code);
            if ($scenario === 'before-store') {
                check(!IncomingStreamMessage::where('topic', $context['topic'])->where('offset', $currentOffset)->exists(), 'Receipt before storage crash');
                $message = app(StoreGpmMessage::class)->handle(transport($context, $p, $currentOffset));
            } elseif (!isset($message) || !in_array($scenario, ['creation-crash', 'commit-crash', 'delivery-crash'])) {
                $message = IncomingStreamMessage::where('topic', $context['topic'])->where('offset', $currentOffset)->sole();
            }
            if ($scenario === 'before-ack') {
                $redelivered = app(StoreGpmMessage::class)->handle(transport($context, $p, $currentOffset));
                check($redelivered->id === $message->id && !$redelivered->wasRecentlyCreated, 'Redelivery did not reuse stored receipt');
            }
            check(countCurations() === (in_array($scenario, ['commit-crash', 'delivery-crash']) ? 2 : 0), 'Partial curations at '.$scenario);
            if (in_array($scenario, ['commit-crash', 'delivery-crash'])) {
                check($message->fresh()->processing_state === 'processed', 'Lost committed result');
                check(StreamMessage::where('topic', $context['topic'].'-out')->whereNull('sent_at')->count() >= 2, 'Lost durable outbox');
                check(Artisan::call('dx:push-pending') === 0, 'Outbox recovery command');
            } else {
                check(StreamMessage::where('topic', $context['topic'].'-out')->count() === 0, 'Rollback left outbound rows');
                check(Artisan::call('dx:retry-gpm', ['ids' => [$message->id], '--import' => true]) === 0, 'Explicit retry failed');
            }
            check(countCurations() === 2 && $message->fresh()->processing_state === 'processed', 'Recovery failed');
            app(ImportApprovedGcepGenes::class)->handle($message->id, true);
            check(countCurations() === 2, 'Replay created more curations');
            check(StreamMessage::where('topic', $context['topic'].'-out')->whereNull('sent_at')->count() === 0, 'Delivery not recovered');
            if ($scenario === 'delivery-crash') {
                $id = $message->fresh()->processing_result['created_curation_ids'][0];
                $deliveries = array_map(fn ($line) => json_decode($line, true), file($context['audit']));
                check(count(array_filter($deliveries, fn ($item) => $item['id'] === $id && $item['event'] === 'created')) === 2, 'Expected at-least-once delivery replay');
            }
            echo json_encode(['scenario' => $scenario, 'passed' => true, 'curations' => 2])."\n";
            unset($message);
        }
    }

    if ($mode === 'queue') {
        Schema::create($context['jobs'], function ($table) {
            $table->bigIncrements('id'); $table->string('queue')->index(); $table->longText('payload');
            $table->unsignedTinyInteger('attempts'); $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at'); $table->unsignedInteger('created_at');
        });
        configureQueue($context);
        $message = receipt(payload(0, 2));
        $result = app(ImportApprovedGcepGenes::class)->handle($message->id);
        check($result->processing_state === 'processed', 'Queue import failed');
        $count = StreamMessage::where('topic', $context['topic'].'-out')->count();
        check($count >= 2 && DB::table($context['jobs'])->count() === $count, 'Messages not durably queued');
        check(!file_exists($context['audit']), 'Published without worker');
        $worker = launch(['mode' => 'work-queue', 'queue' => true]);
        finish($worker);
        check(DB::table($context['jobs'])->count() === 0, 'Jobs remain');
        check(StreamMessage::where('topic', $context['topic'].'-out')->whereNull('sent_at')->count() === 0, 'Queue did not deliver');
        check(count(file($context['audit'])) === $count, 'Queue delivery count');
        echo json_encode(['scenario' => 'separate-process-database-queue', 'passed' => true, 'messages' => $count])."\n";
    }

    if ($mode === 'performance') {
        $queries = 0;
        DB::listen(function () use (&$queries) { $queries++; });
        foreach ([367, 1000, 2000] as $size) {
            clearCurations();
            $message = receipt(payload(0, $size));
            $queries = 0;
            memory_reset_peak_usage();
            $start = hrtime(true);
            $result = app(ImportApprovedGcepGenes::class)->handle($message->id);
            $elapsed = (hrtime(true) - $start) / 1e9;
            $queryCount = $queries;
            $peak = memory_get_peak_usage(true);
            check($result->processing_state === 'processed', 'Large import: '.$result->processing_error);
            $start = hrtime(true);
            app(ImportApprovedGcepGenes::class)->handle($message->id, true);
            $replay = (hrtime(true) - $start) / 1e9;
            check(countCurations() === $size, 'Large import/replay count');
            $represented = receipt(payload(0, $size));
            $skipStart = hrtime(true);
            $skip = app(ImportApprovedGcepGenes::class)->handle($represented->id);
            $skipSeconds = (hrtime(true) - $skipStart) / 1e9;
            check($skip->processing_result['genes_skipped'] === $size && countCurations() === $size, 'Large existing-list skip');
            echo json_encode(['genes' => $size, 'seconds' => round($elapsed, 3), 'peak_mib' => round($peak / 1048576, 2),
                'queries' => $queryCount, 'created' => $result->processing_result['curations_created'],
                'skipped' => $result->processing_result['genes_skipped'], 'represented_skipped' => $skip->processing_result['genes_skipped'],
                'represented_seconds' => round($skipSeconds, 3),
                'replay_seconds' => round($replay, 6)])."\n";
        }
    }

    if ($mode === 'migration') {
        $table = 'gpm_migration_'.$run.'_incoming_stream_messages';
        DB::statement('CREATE TABLE `'.$table.'` LIKE `incoming_stream_messages`');
        config(['database.connections.gpm_migration' => array_merge(config('database.connections.testing'), ['prefix' => 'gpm_migration_'.$run.'_'])]);
        DB::setDefaultConnection('gpm_migration');
        try {
            $migration = require base_path('database/migrations/2026_12_09_000000_add_gpm_processing_to_incoming_stream_messages.php');
            $migration->down();
            Schema::table('incoming_stream_messages', fn ($table) => $table->integer('offset')->change());
            DB::table('incoming_stream_messages')->insert(['key' => 'legacy-verification', 'topic' => 'legacy', 'partition' => 0, 'offset' => 2147483647, 'error_code' => 0, 'payload' => '{"legacy":true}', 'gdm_uuid' => '80a5764f-2ba6-41c6-814f-0a230442f943']);
            $migration->up();
            $legacy = DB::table('incoming_stream_messages')->where('key', 'legacy-verification')->first();
            check($legacy->source === null && $legacy->processing_state === null && $legacy->offset == 2147483647
                && json_decode($legacy->payload, true) === ['legacy' => true]
                && $legacy->gdm_uuid === '80a5764f-2ba6-41c6-814f-0a230442f943', 'Migration changed legacy receipt');
            DB::table('incoming_stream_messages')->insert(['key' => 'large-offset', 'topic' => 'legacy', 'partition' => 0, 'offset' => 2147483648, 'error_code' => 0]);
            $migration->down();
            check(DB::table('incoming_stream_messages')->max('offset') == 2147483648, 'Rollback narrowed offset');
            $migration->up();
            echo json_encode(['scenario' => 'migration-up-down-up-isolated-table', 'passed' => true])."\n";
        } finally {
            DB::setDefaultConnection('testing');
            DB::statement('DROP TABLE `'.$table.'`');
            DB::purge('gpm_migration');
        }
    }
} finally {
    foreach ($processes as $index => $process) file_put_contents($dir.'/process-'.$index.'.log', $process->getOutput().$process->getErrorOutput());
    foreach ($processes as $process) if ($process->isRunning()) $process->stop(0);
    clearCurations();
    DB::table('incoming_stream_messages')->where('topic', $context['topic'])->delete();
    DB::table('expert_panels')->whereIn('id', $panels)->delete();
    foreach (array_reverse($affiliations) as $affiliation) DB::table('affiliations')->where('id', $affiliation['id'])->delete();
    // Delete only the synthetic records actually seeded by this run.
    DB::table('genes')->whereIn('hgnc_id', $seededGeneIds)->delete();
    Schema::dropIfExists($context['jobs']);
    flock($mutex, LOCK_UN);
    fclose($mutex);
}
