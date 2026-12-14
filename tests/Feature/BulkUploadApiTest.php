<?php

namespace Tests\Feature;

use App\Curation;
use App\CurationType;
use App\ExpertPanel;
use App\Gene;
use App\Phenotype;
use App\Rationale;
use App\User;
use App\Http\Controllers\Api\client\BulkUploadApiController;
use Illuminate\Http\Request;
use Tests\TestCase;

class BulkUploadApiTest extends TestCase
{
    protected $fakeCurationSavedEvent = false;

    // This controller currently has no registered route. Exercise its existing
    // request/response contract without inventing an endpoint or changing auth.
    public function test_json_rows_preserve_attributes_associations_dates_and_allow_duplicates(): void
    {
        $panel = factory(ExpertPanel::class)->create();
        $gene = factory(Gene::class)->create();
        $user = factory(User::class)->create();
        $type = CurationType::firstOrFail();
        $phenotype = factory(Phenotype::class)->create();
        $rationale = Rationale::firstOrFail();
        $row = [
            'gene_symbol' => $gene->gene_symbol,
            'curator_email' => $user->email,
            'curation_type' => $type->name,
            'mondo_id' => null,
            'disease_entity_if_there_is_no_mondo_id' => null,
            'rationale_notes' => 'JSON rationale',
            'rationale_1' => $rationale->name,
            'omim_id_1' => $phenotype->mim_number,
            'pmid_1' => 12345,
            'date_uploaded' => '2020-01-02',
            'precuration_date' => '2020-02-03',
        ];
        $response = (new BulkUploadApiController())->uploadJsonRows(new Request([
            'expert_panel_id' => (string) $panel->id, 'rows' => [$row, $row],
        ]));
        $this->assertSame(200, $response->getStatusCode());
        $body = $response->getData(true);
        $this->assertTrue($body['success']);
        $this->assertSame('Bulk rows processed', $body['message']);
        $this->assertCount(2, $body['data']);
        $this->assertNotEquals($body['data'][0]['curation_id'], $body['data'][1]['curation_id']);
        foreach ($body['data'] as $index => $result) {
            $this->assertSame($index + 1, $result['row']);
            $this->assertSame('success', $result['status']);
            $curation = Curation::findOrFail($result['curation_id']);
            $this->assertEquals($panel->id, $curation->expert_panel_id);
            $this->assertEquals($user->id, $curation->curator_id);
            $this->assertEquals($type->id, $curation->curation_type_id);
            $this->assertSame('JSON rationale', $curation->rationale_notes);
            $this->assertSame([12345], $curation->pmids);
            $this->assertEquals([$phenotype->id], $curation->phenotypes->modelKeys());
            $this->assertEquals([$rationale->id], $curation->rationales->modelKeys());
            $this->assertCount(0, $curation->expertPanels);
            foreach (['uploaded' => '2020-01-02', 'precuration' => '2020-02-03'] as $status => $date) {
                $this->assertDatabaseHas('curation_curation_status', [
                    'curation_id' => $curation->id,
                    'curation_status_id' => config('project.curation-statuses.'.$status),
                    'status_date' => $date.' 00:00:00',
                ]);
            }
        }
    }

    public function test_json_validation_response_is_unchanged(): void
    {
        $response = (new BulkUploadApiController())->uploadJsonRows(new Request(['rows' => []]));
        $this->assertSame(422, $response->getStatusCode());
        $body = $response->getData(true);
        $this->assertFalse($body['success']);
        $this->assertSame('Validation failed', $body['message']);
        $this->assertArrayHasKey('expert_panel_id', $body['errors']);
        $this->assertArrayHasKey('rows', $body['errors']);
    }

    public function test_json_failure_keeps_prior_successful_rows_without_a_partial_failed_row(): void
    {
        $panel = factory(ExpertPanel::class)->create();
        $gene = factory(Gene::class)->create();
        $user = factory(User::class)->create();
        $row = [
            'gene_symbol' => $gene->gene_symbol,
            'curator_email' => $user->email,
            'curation_type' => CurationType::firstOrFail()->name,
            'mondo_id' => null,
            'disease_entity_if_there_is_no_mondo_id' => null,
            'rationale_notes' => null,
        ];
        config(['app.bulk_uploading' => false]);
        $response = (new BulkUploadApiController())->uploadJsonRows(new Request([
            'expert_panel_id' => $panel->id,
            'rows' => [$row, array_merge($row, ['omim_id_1' => -1])],
        ]));
        $this->assertSame(500, $response->getStatusCode());
        $this->assertFalse($response->getData(true)['success']);
        $this->assertSame('Server error', $response->getData(true)['message']);
        $this->assertSame(1, $panel->curations()->count());
        $this->assertCount(1, $panel->curations()->first()->statuses);
        $this->assertFalse(config('app.bulk_uploading'));
    }
}
