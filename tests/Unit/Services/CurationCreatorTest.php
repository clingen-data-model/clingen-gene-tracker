<?php

namespace Tests\Unit\Services;

use App\Curation;
use App\ExpertPanel;
use App\Gene;
use App\Phenotype;
use App\Rationale;
use App\StreamMessage;
use App\User;
use App\Services\CurationCreator;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class CurationCreatorTest extends TestCase
{
    protected $fakeCurationSavedEvent = false;
    private ExpertPanel $panel;
    private Gene $gene;
    private CurationCreator $creator;

    public function setUp(): void
    {
        parent::setUp();
        $this->panel = factory(ExpertPanel::class)->create();
        $this->gene = factory(Gene::class)->create([
            'hgnc_id' => 900001, 'gene_symbol' => 'TESTGENE', 'hgnc_name' => 'Test gene',
        ]);
        $this->creator = new CurationCreator();
    }

    public function test_creates_minimal_curation_without_authentication_or_omim_configuration(): void
    {
        config(['app.omim_key' => null]);
        $this->assertGuest();
        $curation = $this->creator->create($this->panel, $this->gene, '2026-11-23T05:00:00.000000Z');

        $this->assertEquals($this->panel->id, $curation->expert_panel_id);
        $this->assertEquals($this->gene->hgnc_id, $curation->hgnc_id);
        $this->assertSame($this->gene->gene_symbol, $curation->gene_symbol);
        foreach (['curator_id', 'curation_type_id', 'mondo_id', 'moi_id', 'rationale_notes'] as $field) {
            $this->assertNull($curation->fresh()->$field);
        }
        $this->assertCount(0, $curation->phenotypes);
        $this->assertCount(0, $curation->rationales);
        $this->assertCount(0, $curation->expertPanels);
        $this->assertCount(1, $curation->statuses);
        $this->assertDatabaseHas('curation_curation_status', [
            'curation_id' => $curation->id,
            'curation_status_id' => config('project.curation-statuses.uploaded'),
            'status_date' => '2026-11-23 05:00:00',
        ]);
        $this->assertDatabaseHas('stream_messages', [
            'message->data->id' => $curation->id, 'message->event_type' => 'created',
        ]);
    }

    public function test_preserves_optional_attributes_associations_and_status_history(): void
    {
        $user = factory(User::class)->create();
        $phenotype = factory(Phenotype::class)->create();
        $rationale = Rationale::firstOrFail();
        $statusId = config('project.curation-statuses.curation-in-progress');
        $curation = $this->creator->create(
            $this->panel, $this->gene, Carbon::parse('2020-01-01'),
            attributes: ['curator_id' => $user->id, 'curation_notes' => 'Preserved', 'rationale_notes' => 'Evidence', 'pmids' => [12345]],
            phenotypeIds: [$phenotype->id],
            rationaleIds: [$rationale->id],
            statusDates: [$statusId => '2020-02-01'],
        );
        $this->assertEquals($user->id, $curation->curator_id);
        $this->assertSame('Preserved', $curation->curation_notes);
        $this->assertSame('Evidence', $curation->rationale_notes);
        $this->assertSame([12345], $curation->pmids);
        $this->assertEquals([$phenotype->id], $curation->phenotypes->modelKeys());
        $this->assertEquals([$rationale->id], $curation->rationales->modelKeys());
        $this->assertEquals($statusId, $curation->fresh()->curation_status_id);
        $this->assertCount(2, $curation->statuses);
        $this->assertDatabaseHas('stream_messages', [
            'message->data->id' => $curation->id, 'message->event_type' => 'updated',
        ]);
    }

    public function test_restores_previous_bulk_state_after_success_and_keeps_manual_date_default(): void
    {
        Carbon::setTestNow('2026-12-01 12:00:00');
        foreach ([false, true, null] as $previous) {
            config(['app.bulk_uploading' => $previous]);
            $curation = $this->creator->create($this->panel->id, $this->gene->gene_symbol);
            $this->assertSame($previous, config('app.bulk_uploading'));
            $this->assertDatabaseHas('curation_curation_status', [
                'curation_id' => $curation->id, 'status_date' => '2026-12-01 12:00:00',
            ]);
        }
    }

    public function test_exception_rolls_back_row_and_outbound_records_and_restores_bulk_state(): void
    {
        $beforeCurations = Curation::count();
        $beforeMessages = StreamMessage::count();
        $level = DB::transactionLevel();
        foreach ([false, true, null] as $previous) {
            config(['app.bulk_uploading' => $previous]);
            try {
                $this->creator->create($this->panel, $this->gene, '2020-01-01', phenotypeIds: [-1]);
                $this->fail('Expected invalid phenotype failure after curation creation.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('phenotype_ids', $e->errors());
            }
            $this->assertSame($previous, config('app.bulk_uploading'));
            $this->assertSame($level, DB::transactionLevel());
            $this->assertSame($beforeCurations, Curation::count());
            $this->assertSame($beforeMessages, StreamMessage::count());
        }
    }

    public function test_outer_transaction_can_roll_back_multiple_successful_creations(): void
    {
        $ids = [];
        $level = DB::transactionLevel();
        try {
            DB::transaction(function () use (&$ids) {
                $ids[] = $this->creator->create($this->panel, $this->gene, '2020-01-01')->id;
                $ids[] = $this->creator->create($this->panel, $this->gene, '2020-01-02')->id;
                throw new RuntimeException('Later import failure');
            });
        } catch (RuntimeException $e) {
            $this->assertSame('Later import failure', $e->getMessage());
        }
        $this->assertCount(2, $ids);
        $this->assertSame($level, DB::transactionLevel());
        foreach ($ids as $id) {
            $this->assertDatabaseMissing('curations', ['id' => $id]);
            $this->assertDatabaseMissing('curation_curation_status', ['curation_id' => $id]);
            $this->assertDatabaseMissing('stream_messages', ['message->data->id' => $id]);
        }
    }
}
