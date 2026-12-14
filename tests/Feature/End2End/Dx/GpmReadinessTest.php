<?php

namespace Tests\Feature\End2End\Dx;

use App\{Affiliation, ExpertPanel, Gene, Curation};
use App\DataExchange\Actions\{StoreGpmMessage, RouteGpmMessage, ImportApprovedGcepGenes};
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GpmReadinessTest extends TestCase
{
    protected $fakeCurationSavedEvent = false;

    public static function dates(): array
    {
        return [
            ['UTC', '2026-11-23T01:30:00+02:00', '2026-11-22 23:30:00'],
            ['America/New_York', '2026-11-23T01:30:00+02:00', '2026-11-22 18:30:00'],
            ['UTC', '2026-03-08T06:59:59Z', '2026-03-08 06:59:59'],
            ['America/New_York', '2026-03-08T06:59:59Z', '2026-03-08 01:59:59'],
            ['America/New_York', '2026-03-08T07:00:00Z', '2026-03-08 03:00:00'],
            ['UTC', '2026-11-01T06:00:00Z', '2026-11-01 06:00:00'],
            ['America/New_York', '2026-11-01T05:30:00Z', '2026-11-01 01:30:00'],
            ['America/New_York', '2026-11-01T06:30:00Z', '2026-11-01 01:30:00'],
        ];
    }

    private function receipt(string $date)
    {
        $parent = factory(Affiliation::class)->create(['clingen_id' => 9900500, 'affiliation_type_id' => 1]);
        $affiliation = factory(Affiliation::class)->create(['clingen_id' => 9900501, 'affiliation_type_id' => 3, 'parent_id' => $parent->id]);
        factory(ExpertPanel::class)->create(['affiliation_id' => $affiliation->id]);
        factory(Gene::class)->create(['hgnc_id' => 990099, 'gene_symbol' => 'GPMDATE']);
        $payload = ['event_type' => 'gcep_final_approval', 'schema_version' => '2.0.2', 'data' => [
            'date_approved' => $date, 'group' => ['uuid' => '80a5764f-2ba6-41c6-814f-0a230442f943', 'affiliation_id' => '9900501', 'type' => 'gcep'],
            'scope' => ['genes' => [['hgnc_id' => 990099, 'gene_symbol' => 'GPMDATE']]]]];
        return app(StoreGpmMessage::class)->handle((object) ['topic_name' => config('dx.topics.incoming.gpm-general-events'),
            'partition' => 0, 'offset' => 301, 'payload' => json_encode($payload)]);
    }

    #[DataProvider('dates')]
    public function test_dates_and_retry_across_runtime_timezones(string $timezone, string $approval, string $expected): void
    {
        $original = date_default_timezone_get();
        try {
            date_default_timezone_set($timezone);
            $message = $this->receipt($approval);
            $this->artisan('dx:retry-gpm', ['ids' => [$message->id], '--import' => true])->assertSuccessful();
            $message->refresh();
            $id = $message->processing_result['created_curation_ids'][0];
            $this->assertSame($expected, DB::table('curation_curation_status')->where('curation_id', $id)->value('status_date'));
            $this->assertSame(substr($expected, 0, 10), DB::table('curation_expert_panel')->where('curation_id', $id)->value('start_date'));
            $before = $message->getAttributes();
            date_default_timezone_set($timezone === 'UTC' ? 'America/New_York' : 'UTC');
            app(ImportApprovedGcepGenes::class)->handle($message->id, true);
            $this->assertSame($before, $message->fresh()->getAttributes());
            $this->assertSame($expected, DB::table('curation_curation_status')->where('curation_id', $id)->value('status_date'));
        } finally {
            date_default_timezone_set($original);
        }
    }

    public static function invalidDates(): array
    {
        return [['2026-02-30T00:00:00Z'], ['2026-11-23'], ['not a date'], ['2026-11-23T05:00:00+25:00']];
    }

    #[DataProvider('invalidDates')]
    public function test_invalid_approval_dates_never_use_processing_date(string $date): void
    {
        $message = $this->receipt($date);
        $this->artisan('dx:retry-gpm', ['ids' => [$message->id], '--import' => true])->assertFailed();
        $this->assertSame('failed', $message->fresh()->processing_state);
        $this->assertNull($message->fresh()->processed_at);
        $this->assertSame(0, Curation::where('hgnc_id', 990099)->count());
    }

    public function test_scheduler_gates_preserve_gci_and_mondo_schedules(): void
    {
        $this->assertFalse(config('dx.gpm.import'));
        $kernel = app(\Illuminate\Contracts\Console\Kernel::class);
        $events = function (bool $global, bool $gpm) use ($kernel) {
            config(['dx.consume' => $global, 'dx.gpm.consume' => $gpm]);
            $schedule = new Schedule();
            $this->invokeMethod($kernel, 'schedule', [$schedule]);
            return collect($schedule->events())->filter(fn ($event) => preg_match('/gci:consume|dx:consume-mondo|dx:consume-gpm/', $event->command))->values();
        };
        $disabled = $events(true, false);
        $enabled = $events(true, true);
        $this->assertCount(2, $disabled);
        $this->assertCount(3, $enabled);
        foreach ($disabled as $event) {
            $same = $enabled->first(fn ($candidate) => $candidate->command === $event->command);
            $this->assertSame($event->expression, $same->expression);
            $this->assertSame($event->withoutOverlapping, $same->withoutOverlapping);
        }
        $gpm = $enabled->first(fn ($event) => str_contains($event->command, 'dx:consume-gpm'));
        $this->assertSame('*/10 * * * *', $gpm->expression);
        $this->assertTrue($gpm->withoutOverlapping);
        $this->assertCount(0, $events(false, true));
    }
}
