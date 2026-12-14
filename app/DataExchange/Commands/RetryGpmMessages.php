<?php

namespace App\DataExchange\Commands;

use App\IncomingStreamMessage;
use App\DataExchange\Actions\RouteGpmMessage;
use App\DataExchange\Actions\ImportApprovedGcepGenes;
use Illuminate\Console\Command;

class RetryGpmMessages extends Command
{
    protected $signature = 'dx:retry-gpm {ids* : Explicit failed or pending GPM message IDs} {--import : Import the selected canonical approvals, including deferred receipts}';
    protected $description = 'Retry routing, or explicitly import selected GPM approvals';

    public function handle(RouteGpmMessage $route): int
    {
        $ids = array_unique($this->argument('ids'));
        foreach ($ids as $id) {
            if (!ctype_digit((string) $id) || !IncomingStreamMessage::where('source', 'gpm')
                ->whereIn('processing_state', ['failed', 'pending'])->whereKey($id)->exists()) {
                $this->error('Every ID must identify a failed or pending GPM receipt. No messages retried.');
                return self::FAILURE;
            }
        }
        $failed = false;
        foreach ($ids as $id) {
            $message = IncomingStreamMessage::findOrFail($id);
            if (!$this->option('import') || !$message->canonical_approval_key) {
                $message = $route->handle((int) $id, true);
            }
            if ($this->option('import') && $message->canonical_approval_key
                && in_array($message->processing_state, ['pending', 'failed'])) {
                $message = app(ImportApprovedGcepGenes::class)->handle((int) $id, true);
            }
            $this->line($message->id.': '.$message->processing_state);
            $failed = $failed || $message->processing_state === 'failed';
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
