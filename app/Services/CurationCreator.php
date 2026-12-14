<?php

namespace App\Services;

use App\Curation;
use App\CurationStatus;
use App\ExpertPanel;
use App\Gene;
use App\Jobs\Curations\AddStatus;
use App\Jobs\Curations\SyncPhenotypes;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

class CurationCreator
{
    /**
     * Create one curation from caller-validated data. Legacy uploads may supply
     * a panel ID and symbol; integrations should supply resolved models.
     *
     * Status dates are keyed by status ID. Null upload dates retain the manual
     * upload default of now. This deliberately preserves bulk ownership and
     * event behavior: no initial ownership history, and events are not deferred.
     * The database transaction nests within a caller's multi-curation transaction;
     * callers must separately arrange transaction-safe external publishing.
     */
    public function create(
        ExpertPanel|int $panel,
        Gene|string $gene,
        DateTimeInterface|string|null $uploadDate = null,
        array $attributes = [],
        array $phenotypeIds = [],
        array $rationaleIds = [],
        array $statusDates = [],
    ): Curation {
        $previousBulkUploading = config('app.bulk_uploading');
        config(['app.bulk_uploading' => true]);

        try {
            return DB::transaction(function () use ($panel, $gene, $uploadDate, $attributes, $phenotypeIds, $rationaleIds, $statusDates) {
                // Shared lock with approved-list imports. Manual callers still
                // intentionally allow duplicates; automatic callers recheck first.
                ExpertPanel::whereKey($panel instanceof ExpertPanel ? $panel->id : $panel)->lockForUpdate()->firstOrFail();
                $identity = ['gene_symbol' => $gene instanceof Gene ? $gene->gene_symbol : $gene];
                if ($gene instanceof Gene) {
                    $identity['hgnc_id'] = $gene->hgnc_id;
                    $identity['hgnc_name'] = $gene->hgnc_name;
                }
                $identity['expert_panel_id'] = $panel instanceof ExpertPanel ? $panel->id : $panel;
                $curation = Curation::create(array_merge($attributes, $identity));

                SyncPhenotypes::dispatchSync($curation, $phenotypeIds);
                $curation->rationales()->sync($rationaleIds);

                $uploadedStatus = CurationStatus::findOrFail(config('project.curation-statuses.uploaded'));
                if ($uploadDate !== null) {
                    AddStatus::dispatchSync($curation, $uploadedStatus, $uploadDate);
                }
                if (!$curation->fresh()->statuses()->find($uploadedStatus->id)) {
                    AddStatus::dispatchSync($curation, $uploadedStatus);
                }

                foreach ($statusDates as $statusId => $date) {
                    AddStatus::dispatchSync($curation, CurationStatus::findOrFail($statusId), $date);
                }

                return $curation;
            });
        } finally {
            config(['app.bulk_uploading' => $previousBulkUploading]);
        }
    }
}
