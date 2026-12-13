<?php

namespace Tests\Unit\Http\Controllers\Api;

use Tests\TestCase;
use GuzzleHttp\Psr7\Response;
use App\Clients\Omim\OmimEntry;
use App\Contracts\OmimClient;
use Tests\Traits\GetsOmimClient;
use Illuminate\Foundation\Testing\DatabaseTransactions;

/**
 * @group omim
 * @group omim-controller
 * @group api
 *
 */
#[\PHPUnit\Framework\Attributes\Group('omim')]
#[\PHPUnit\Framework\Attributes\Group('omim-controller')]
#[\PHPUnit\Framework\Attributes\Group('api')]
class OmimControllerTest extends TestCase
{
    use DatabaseTransactions;
    use GetsOmimClient;

    private $user;

    public function setUp(): void
    {
        parent::setUp();
        $this->user = factory(\App\User::class)->create();
    }
    /**
     * @test
     */
    #[\PHPUnit\Framework\Attributes\Test]
    public function gets_an_entity_from_omim()
    {
        $json = file_get_contents(base_path('tests/files/omim_api/entry_response.json'));
        $this->instance(OmimClient::class, $this->getOmimClient([new Response(200, [], $json)]));
        $omimEntryResponse = json_decode($json);
        $entry = new OmimEntry($omimEntryResponse->omim->entryList[0]->entry);
        $response = $this->actingAs($this->user, 'api')
            ->call('GET', '/api/omim/entry?mim_number=100100');
        $response->assertJson($entry->toArray());
    }

    /**
     * @test
     */
    #[\PHPUnit\Framework\Attributes\Test]
    public function searches_omim_entries()
    {
        $json = file_get_contents(base_path('tests/files/omim_api/search_response.json'));
        $this->instance(OmimClient::class, $this->getOmimClient([new Response(200, [], $json)]));
        $omimEntryResponse = json_decode($json, true);
        $this->actingAs($this->user, 'api')
            ->call('GET', '/api/omim/search?search=myl2')
            ->assertJsonFragment($omimEntryResponse['omim']['searchResponse']['entryList'][0]['entry'])
            ->assertJsonFragment($omimEntryResponse['omim']['searchResponse']['entryList'][1]['entry'])
            ->assertJsonFragment($omimEntryResponse['omim']['searchResponse']['entryList'][2]['entry'])
            ->assertJsonFragment($omimEntryResponse['omim']['searchResponse']['entryList'][3]['entry'])
            ->assertJsonFragment($omimEntryResponse['omim']['searchResponse']['entryList'][4]['entry'])
            ->assertJsonFragment($omimEntryResponse['omim']['searchResponse']['entryList'][5]['entry']);
    }

    /**
     * @test
     */
    #[\PHPUnit\Framework\Attributes\Test]
    public function checks_to_see_if_gene_symbol_is_valid()
    {
        $this->actingAs($this->user, 'api')
            ->call('GET', '/api/omim/gene/MLTN1')
            ->assertStatus(404)
            ->assertSee('No HGNC gene symbol was found for MLTN1');

        $this->actingAs($this->user, 'api')
            ->call('GET', '/api/omim/gene/BRCA1')
            ->assertStatus(200);
    }
}
