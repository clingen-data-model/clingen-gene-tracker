<?php

namespace Tests\Unit\Rules;

use App\Rules\ValidOmimId;
use Tests\TestCase;
use GuzzleHttp\Psr7\Response;
use Tests\Traits\GetsOmimClient;

class ValidOmimIdTest extends TestCase
{
    use GetsOmimClient;

    /**
     * @test
     */
    #[\PHPUnit\Framework\Attributes\Test]
    public function fails_when_not_a_valid_omim_id()
    {
        $rule = new ValidOmimId($this->getOmimClient([
            new Response(200, [], '{"omim": {"entryList": []}}'),
        ]));

        $this->assertFalse($rule->passes('isolated_phenotype', '123456'));
    }

    /**
     * @test
     */
    #[\PHPUnit\Framework\Attributes\Test]
    public function passes_when_valid_omim_id()
    {
        $rule = new ValidOmimId($this->getOmimClient([
            new Response(200, [], file_get_contents(base_path('tests/files/omim_api/607084_with_geneMap.json'))),
        ]));

        $this->assertTrue($rule->passes('isolated_phenotype', '608679'));
    }
}
