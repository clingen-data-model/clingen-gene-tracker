<?php

namespace App\Actions;

use App\ApiClient;
use Illuminate\Console\Command;
use Lorisleiva\Actions\Concerns\AsCommand;

class ApiClientDeleteToken
{
    use AsCommand;

    public $commandSignature = 'api-client:delete-token {id : ID of the ApiClient.} {tokenId : ID of the token to delete.}';

    public function handle(ApiClient $apiClient, int $tokenId): void
    {
        $apiClient->tokens()->whereKey($tokenId)->firstOrFail()->delete();
    }

    public function asCommand(Command $command)
    {
        $apiClient = ApiClient::findOrFail($command->argument('id'));
        $tokenId = (int) $command->argument('tokenId');

        $this->handle($apiClient, $tokenId);

        $command->info('Deleted token '.$tokenId.' for ApiClient '.$apiClient->name.'.');
    }
}
