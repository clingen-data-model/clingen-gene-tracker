<?php

namespace Tests\Support;

use App\Clients\OmimClient;
use App\Clients\Omim\OmimEntryContract;
use App\Services\BulkCurationProcessor;
use App\Phenotype;
use Mockery;
use ReflectionProperty;

trait MocksBulkUploadOmim
{
    private function createBulkUploadPhenotypes(): void
    {
        // The good XLSX fixture references these local phenotype records.
        foreach ([608758, 605724, 194070, 114480, 612555, 613029, 155255, 613347, 176807] as $mimNumber) {
            if (!Phenotype::findByMimNumber($mimNumber)) {
                factory(Phenotype::class)->create(['mim_number' => $mimNumber]);
            }
        }
    }

    private function mockBulkUploadOmim(BulkCurationProcessor $processor)
    {
        $entry = Mockery::mock(OmimEntryContract::class);
        $entry->shouldReceive('isValid')->andReturn(true);
        $mock = Mockery::mock(OmimClient::class);
        $mock->shouldReceive('getEntry')->andReturn($entry)->byDefault();

        // The legacy processor constructs its own client, bypassing container bindings.
        (new ReflectionProperty($processor, 'omim'))->setValue($processor, $mock);

        return $mock;
    }
}
