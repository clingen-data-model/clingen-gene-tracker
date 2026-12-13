<?php

namespace Tests\Traits;

use Mockery;
use App\Clients\Omim\OmimEntry;
use App\Clients\Omim\NullOmimEntry;
use App\Contracts\OmimClient;

trait FakesOmimClient
{
    /**
     * Bind an OMIM client whose getEntry() returns a valid entry (one with a
     * phenotype map), or a not-found entry for any of $invalidMimNumbers.
     */
    protected function fakeOmimClient(array $invalidMimNumbers = []): void
    {
        $validEntry = new OmimEntry(json_decode(file_get_contents(base_path('tests/files/omim_api/607084_with_geneMap.json')))->omim->entryList[0]->entry);

        $client = Mockery::mock(OmimClient::class)->shouldIgnoreMissing();
        $client->shouldReceive('getEntry')->andReturnUsing(
            fn ($mimNumber) => in_array($mimNumber, $invalidMimNumbers) ? new NullOmimEntry() : $validEntry
        );
        $this->instance(OmimClient::class, $client);
    }
}
