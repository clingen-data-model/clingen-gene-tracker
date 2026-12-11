<?php
namespace Tests\Feature;

use App\{Curation, ExpertPanel, StreamMessage, User};
use App\Mail\Curations\TransferNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

#[\PHPUnit\Framework\Attributes\Group('curation-ownership')]
class CurationOwnershipHistoryTest extends TestCase
{
    private function history(Curation $c)
    {
        return DB::table('curation_expert_panel')->where('curation_id', $c->id)->orderBy('id')->get();
    }

    private function panelWithCoordinator(): ExpertPanel
    {
        $panel = factory(ExpertPanel::class)->create();
        $panel->users()->attach(factory(User::class)->create()->id, ['is_coordinator' => true]);
        return $panel;
    }

    public function test_creation_opens_one_history_row_without_transfer_mail(): void
    {
        Mail::fake();
        $panel = $this->panelWithCoordinator();
        $c = factory(Curation::class)->create(['expert_panel_id' => $panel->id]);

        $history = $this->history($c);
        $this->assertCount(1, $history);
        $this->assertEquals($panel->id, $history[0]->expert_panel_id);
        $this->assertNull($history[0]->end_date);
        Mail::assertNotSent(TransferNotification::class);
    }

    public function test_bulk_upload_creation_also_opens_history(): void
    {
        config(['app.bulk_uploading' => true]);
        $panel = factory(ExpertPanel::class)->create();
        $c = factory(Curation::class)->create(['expert_panel_id' => $panel->id]);

        $this->assertCount(1, $this->history($c));
    }

    public function test_saves_that_do_not_change_owner_leave_history_alone(): void
    {
        Mail::fake();
        $panel = $this->panelWithCoordinator();
        $c = factory(Curation::class)->create(['expert_panel_id' => $panel->id]);
        $before = $this->history($c)->toArray();

        $c->update(['curation_notes' => 'unrelated change']);
        $c->assignExpertPanel($panel->id, '2026-02-01')->save();

        $this->assertEquals($before, $this->history($c)->toArray());
        Mail::assertNotSent(TransferNotification::class);
    }

    public function test_owner_change_closes_old_row_opens_new_and_notifies_once(): void
    {
        Mail::fake();
        $a = factory(ExpertPanel::class)->create();
        $b = $this->panelWithCoordinator();
        $c = factory(Curation::class)->create(['expert_panel_id' => $a->id, 'created_at' => '2026-01-01 12:00:00']);

        $c->assignExpertPanel($b->id, '2026-02-01')->save();

        $history = $c->expertPanels()->get();
        $this->assertCount(2, $history);
        $this->assertSame('2026-02-01', $history->firstWhere('id', $a->id)->pivot->end_date->toDateString());
        $this->assertSame('2026-02-01', $history->firstWhere('id', $b->id)->pivot->start_date->toDateString());
        $this->assertNull($history->firstWhere('id', $b->id)->pivot->end_date);
        $this->assertEquals($b->id, $c->fresh()->expert_panel_id);
        Mail::assertSent(TransferNotification::class, 1);
    }

    public function test_owner_change_and_other_fields_produce_one_updated_message(): void
    {
        Mail::fake();
        $a = factory(ExpertPanel::class)->create();
        $b = factory(ExpertPanel::class)->create();
        $c = factory(Curation::class)->create(['expert_panel_id' => $a->id]);
        $before = StreamMessage::count();

        $c->assignExpertPanel($b->id, '2026-02-01')->fill(['mondo_id' => 'MONDO:0000001'])->save();

        $this->assertSame(1, StreamMessage::count() - $before);
    }

    public function test_returning_to_a_previous_owner_keeps_the_earlier_period(): void
    {
        Mail::fake();
        $a = factory(ExpertPanel::class)->create();
        $b = factory(ExpertPanel::class)->create();
        $c = factory(Curation::class)->create(['expert_panel_id' => $a->id, 'created_at' => '2026-01-01 12:00:00']);

        $c->assignExpertPanel($b->id, '2026-02-01')->save();
        $c->assignExpertPanel($a->id, '2026-03-01')->save();

        $periods = $this->history($c)->map(fn ($r) => [
            $r->expert_panel_id, substr($r->start_date, 0, 10), $r->end_date ? substr($r->end_date, 0, 10) : null,
        ])->all();
        $this->assertEquals([
            [$a->id, '2026-01-01', '2026-02-01'],
            [$b->id, '2026-02-01', '2026-03-01'],
            [$a->id, '2026-03-01', null],
        ], $periods);
    }

    public function test_owner_change_repairs_missing_previous_history(): void
    {
        Mail::fake();
        $a = factory(ExpertPanel::class)->create();
        $b = factory(ExpertPanel::class)->create();
        $c = factory(Curation::class)->create(['expert_panel_id' => $a->id, 'created_at' => '2026-01-01 12:00:00']);
        // Simulates legacy data that never got an opening row.
        $c->expertPanels()->detach();

        $c->assignExpertPanel($b->id, '2026-02-01')->save();

        $history = $c->expertPanels()->get();
        $this->assertCount(2, $history);
        $this->assertSame('2026-01-01', $history->firstWhere('id', $a->id)->pivot->start_date->toDateString());
        $this->assertSame('2026-02-01', $history->firstWhere('id', $a->id)->pivot->end_date->toDateString());
        $this->assertNull($history->firstWhere('id', $b->id)->pivot->end_date);
    }
}
