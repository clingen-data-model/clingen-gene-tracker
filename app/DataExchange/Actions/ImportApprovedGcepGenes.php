<?php

namespace App\DataExchange\Actions;

use App\Affiliation;
use App\Curation;
use App\ExpertPanel;
use App\Gene;
use App\IncomingStreamMessage;
use App\Jobs\Curations\SetOwner;
use App\Services\CurationCreator;
use App\DataExchange\CurationImportOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

class ImportApprovedGcepGenes
{
    public function __construct(
        private GpmApprovalIdentity $identity,
        private CurationCreator $creator,
        private CurationImportOutbox $outbox,
    ) {}

    public function handle(int $id, bool $retryFailed = false): IncomingStreamMessage
    {
        $result = [];
        try {
            return DB::transaction(function () use ($id, $retryFailed, &$result) {
                $message = IncomingStreamMessage::where('source', 'gpm')->lockForUpdate()->findOrFail($id);
                if (in_array($message->processing_state, ['processed', 'ignored'])
                    || ($message->processing_state === 'failed' && !$retryFailed)) return $message;

                $result = [
                    'reason' => 'imported', 'expert_panel_id' => null, 'approval_date' => null,
                    'genes_received' => 0, 'genes_distinct' => 0, 'curations_created' => 0, 'genes_skipped' => 0,
                    'created_curation_ids' => [], 'skipped_curation_ids' => [], 'warnings' => [], 'review_required' => [],
                ];
                if ($message->event_type !== 'gcep_final_approval' || !$message->approval_key
                    || $message->canonical_approval_key !== $message->approval_key) {
                    throw new InvalidArgumentException('Receipt is not a routed canonical GCEP approval. Route it before importing.');
                }
                $payload = json_decode(base64_decode($message->raw_payload_base64, true), true, 512, JSON_THROW_ON_ERROR);
                if (($payload['event_type'] ?? null) !== 'gcep_final_approval') {
                    throw new InvalidArgumentException('Stored payload is not a GCEP approval.');
                }
                $identity = $this->identity->handle($payload);
                if ($identity['key'] !== $message->approval_key || $identity['fingerprint'] !== $message->approval_fingerprint) {
                    throw new InvalidArgumentException('Stored approval identity changed; manual review required.');
                }
                if (IncomingStreamMessage::where('approval_key', $message->approval_key)
                    ->where('approval_fingerprint', '!=', $message->approval_fingerprint)->exists()) {
                    $result['review_required'][] = ['reason' => 'approval_conflict'];
                    throw new InvalidArgumentException('Conflicting approval receipts must be resolved before import.');
                }

                $date = CarbonImmutable::parse($payload['data']['date_approved'])->setTimezone(date_default_timezone_get());
                $result['approval_date'] = $date->toIso8601String();
                $panel = $this->resolvePanel($payload['data']['group']['affiliation_id']);
                $result['expert_panel_id'] = $panel->id;
                $genes = $this->resolveGenes($payload['data']['scope']['genes'], $result);

                // Panel lock is shared with both manual Bulk Upload paths. Recheck
                // current ownership after acquiring it, never from a stale snapshot.
                $symbols = $genes->flatMap(fn ($gene) => [$gene->gene_symbol, ...($gene->previous_symbols ?? [])])->unique()->values();
                $existing = Curation::withTrashed()->where(function ($query) use ($genes, $symbols) {
                    $query->whereIn('hgnc_id', $genes->keys())
                        ->orWhere(fn ($legacy) => $legacy->whereNull('hgnc_id')->whereIn('gene_symbol', $symbols));
                })
                    ->with(['expertPanels' => fn ($query) => $query->lockForUpdate()])->lockForUpdate()->get();
                foreach ($existing->whereNull('hgnc_id') as $legacy) {
                    $result['review_required'][] = ['curation_id' => $legacy->id, 'reason' => 'missing_hgnc_identity'];
                }
                // Large represented lists must not rescan every hydrated model
                // for every gene. Preserve all matching curations in each group.
                $existingByGene = $existing->whereNotNull('hgnc_id')->groupBy('hgnc_id');
                $create = [];
                foreach ($genes as $hgncId => $gene) {
                    $matches = $existingByGene->get($hgncId, collect());
                    foreach ($matches as $curation) {
                        $former = $curation->expert_panel_id != $panel->id
                            && $curation->expertPanels->contains('id', $panel->id);
                        if ($curation->trashed() || $curation->archived_at || $former) {
                            $result['review_required'][] = [
                                'hgnc_id' => $hgncId, 'curation_id' => $curation->id,
                                'reason' => $curation->trashed() ? 'deleted' : ($curation->archived_at ? 'archived' : 'formerly_owned'),
                            ];
                        }
                    }
                    $current = $matches->filter(fn ($c) => $c->expert_panel_id == $panel->id && !$c->trashed() && !$c->archived_at);
                    if ($current->isNotEmpty()) {
                        $result['genes_skipped']++;
                        array_push($result['skipped_curation_ids'], ...$current->modelKeys());
                    } else {
                        $create[] = $gene;
                    }
                }
                if ($result['review_required']) {
                    throw new InvalidArgumentException('Historical curations require review; no curations imported. See review_required IDs.');
                }

                return $this->outbox->withinImport(function () use ($message, $panel, $create, $date, &$result) {
                    foreach ($create as $gene) {
                        $curation = $this->creator->create($panel, $gene, $date);
                        SetOwner::initialize($curation, $date);
                        $result['created_curation_ids'][] = $curation->id;
                    }
                    $result['curations_created'] = count($result['created_curation_ids']);
                    if ($result['genes_received'] === 0) $result['reason'] = 'empty_approved_list';
                    $message->update([
                        'processing_state' => 'processed', 'processed_at' => now(),
                        'processing_attempts' => $message->processing_attempts + 1,
                        'last_attempt_at' => now(), 'processing_error' => null, 'processing_result' => $result,
                    ]);
                    // Outbox persistence follows within the same transaction.
                    // No successful state is visible unless everything commits.
                    return $message;
                });
            }, 3);
        } catch (Throwable $e) {
            $result['reason'] = $e instanceof InvalidArgumentException ? 'import_validation_failed' : 'import_exception';
            $result['created_curation_ids'] = [];
            $result['curations_created'] = 0;
            $message = DB::transaction(function () use ($id, $e, $result) {
                $message = IncomingStreamMessage::where('source', 'gpm')->lockForUpdate()->findOrFail($id);
                // A concurrent successful attempt must never be downgraded.
                if (in_array($message->processing_state, ['processed', 'ignored'])) return $message;
                $message->update([
                    'processing_state' => 'failed', 'processing_attempts' => $message->processing_attempts + 1,
                    'last_attempt_at' => now(), 'processing_result' => $result,
                    'processing_error' => $e instanceof InvalidArgumentException
                        ? $e->getMessage() : get_class($e).': import rolled back; see application logs.',
                ]);
                return $message;
            });
            if (!$e instanceof InvalidArgumentException) report($e);
            return $message;
        }
    }

    private function resolvePanel(string|int $externalId): ExpertPanel
    {
        $affiliation = Affiliation::where('clingen_id', $externalId)->lockForUpdate()->first();
        if (!$affiliation || $affiliation->affiliation_type_id != config('affiliations.types.gcep')
            || !$affiliation->parent_id || !$affiliation->parent()->exists()) {
            throw new InvalidArgumentException('External affiliation '.$externalId.' must identify an available GCEP subgroup, not a parent affiliation.');
        }
        $panels = ExpertPanel::where('affiliation_id', $affiliation->id)->lockForUpdate()->get();
        if ($panels->count() !== 1) {
            throw new InvalidArgumentException('External affiliation '.$externalId.' matches '.$panels->count().' Expert Panels; exactly one is required.');
        }
        return $panels->sole();
    }

    private function resolveGenes(array $entries, array &$result)
    {
        $result['genes_received'] = count($entries);
        $ids = array_map(fn ($entry) => (int) preg_replace('/^HGNC:/i', '', (string) $entry['hgnc_id']), $entries);
        $result['genes_distinct'] = count(array_unique($ids));
        $genes = Gene::withTrashed()->whereIn('hgnc_id', $ids)->get()->keyBy('hgnc_id');
        $symbolMatches = Gene::withTrashed()->whereIn('gene_symbol', array_column($entries, 'gene_symbol'))->get()->groupBy('gene_symbol');
        foreach ($entries as $index => $entry) {
            $id = $ids[$index];
            $gene = $genes->get($id);
            if (!$gene || $gene->trashed() || $gene->hgnc_status !== 'Approved') {
                throw new InvalidArgumentException('HGNC:'.$id.' is unknown, withdrawn, or unavailable; refresh/reference-check HGNC data before retry.');
            }
            $symbol = $entry['gene_symbol'];
            if ($symbolMatches->get($symbol, collect())->contains(fn ($match) => $match->hgnc_id != $id)) {
                throw new InvalidArgumentException('Symbol '.$symbol.' conflicts with HGNC:'.$id.'.');
            }
            if ($symbol !== $gene->gene_symbol) {
                if (!in_array($symbol, $gene->previous_symbols ?? [], true)) {
                    throw new InvalidArgumentException('Symbol '.$symbol.' is not the canonical or a recognized historical symbol for HGNC:'.$id.'.');
                }
                $result['warnings'][] = 'HGNC:'.$id.': historical symbol '.$symbol.' replaced by '.$gene->gene_symbol.'.';
            }
        }
        return $genes;
    }
}
