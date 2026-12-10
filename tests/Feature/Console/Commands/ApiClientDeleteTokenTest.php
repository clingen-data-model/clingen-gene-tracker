<?php

namespace Tests\Feature\Console\Commands;

use App\ApiClient;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ApiClientDeleteTokenTest extends TestCase
{
    use DatabaseTransactions;

    #[\PHPUnit\Framework\Attributes\Test]
    public function deletes_only_the_named_clients_token(): void
    {
        $client = ApiClient::factory()->create();
        $other = ApiClient::factory()->create();
        $token = $client->createToken('t')->accessToken;
        $otherToken = $other->createToken('o')->accessToken;

        $this->artisan('api-client:delete-token', ['id' => $client->id, 'tokenId' => $token->id])
            ->assertSuccessful();

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $otherToken->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function refuses_a_token_belonging_to_another_client(): void
    {
        $client = ApiClient::factory()->create();
        $otherToken = ApiClient::factory()->create()->createToken('o')->accessToken;

        $this->expectException(ModelNotFoundException::class);
        $this->artisan('api-client:delete-token', ['id' => $client->id, 'tokenId' => $otherToken->id])->run();
    }
}
