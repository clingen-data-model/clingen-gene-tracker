<?php

namespace App\Jobs;

use App\Curation;
use App\Affiliation;
use App\ExpertPanel;
use App\Gci\GciMessage;
use App\ModeOfInheritance;
use Illuminate\Bus\Queueable;
use App\Gci\GciClassificationMap;
use App\Jobs\Curations\AddStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Exceptions\GciSyncException;
use Illuminate\Queue\SerializesModels;
use App\DataExchange\Maps\GciStatusMap;
use Illuminate\Queue\InteractsWithQueue;
use App\Jobs\Curations\AddClassification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use App\DataExchange\Contracts\GeneValidityCurationUpdateJob;


class UpdateCurationFromGeneValidityMessage implements ShouldQueue, GeneValidityCurationUpdateJob
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $curation;
    protected $gciMessage;
    protected $statusMap;
    protected $classificationMap;

    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct(GciStatusMap $statusMap, GciClassificationMap $classificationMap, Curation $curation, GciMessage $gciMessage)
    {
        $this->curation = $curation;
        $this->gciMessage = $gciMessage;
        $this->statusMap = $statusMap;
        $this->classificationMap = $classificationMap;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        $attributes = [
            'gdm_uuid' => $this->gciMessage->uuid,
            // Also covers disease-change events.
            'mondo_id' => $this->gciMessage->mondoId,
        ];

        // Writing null after a failed lookup would discard the curated value.
        $moi = $this->findMoi();
        if ($moi) {
            $attributes['moi_id'] = $moi->id;
        }

        $newExpertPanel = null;
        if ($this->gciMessage->isGdmTransfer()) {
            $newExpertPanel = $this->findTransferExpertPanel();
            if ($newExpertPanel) {
                $this->curation->assignExpertPanel($newExpertPanel->id, $this->gciMessage->transferDate);
            }
            // performed_by is the group giving the curation up.
            $affiliation = $this->findAffiliation($this->gciMessage->transferTo?->id, 'content.transfer_to.id');
        } else {
            $affiliation = $this->findAffiliation($this->gciMessage->affiliation?->id, 'performed_by.on_behalf_of.id');
        }
        if ($affiliation) {
            $attributes['affiliation_id'] = $affiliation->id;
        }

        // One save, so a transfer produces one Dx message carrying all of its changes.
        DB::transaction(fn () => $this->curation->fill($attributes)->save());

        if ($this->gciMessage->isCreate()) {
            return;
        }

        if ($newExpertPanel && $this->gciMessage->hasContentNotes()) {
            dispatch(new AddNote(
                subject: $this->curation,
                content: 'Transferred to '.$newExpertPanel->name.'. Notes from GCI: '.$this->gciMessage->contentNotes,
                topic: 'curation transfer (via GCI)',
                author: null
            ));
        }

        if ($this->gciMessage->hasStatus()) {
            $this->addStatus();
            $this->addClassification();
        }
    }

    private function findAffiliation(?string $clingenId, string $source): ?Affiliation
    {
        $affiliation = $clingenId ? Affiliation::findByClingenId($clingenId) : null;

        if (!$affiliation) {
            Log::warning('GCI sync: Affiliation not found for ClinGen affiliation id', [
                'affiliation_id' => $clingenId,
                'source' => $source,
                'curation_uuid' => $this->curation->uuid ?? null,
                'gdm_uuid' => $this->gciMessage->uuid ?? null,
            ]);
        }

        return $affiliation;
    }

    private function findTransferExpertPanel(): ?ExpertPanel
    {
        $gcepId = $this->gciMessage->transferTo?->gcep_id;
        $expertPanel = $gcepId ? ExpertPanel::findByAffiliationId($gcepId) : null;

        if (!$expertPanel) {
            Log::warning('GCI transfer: ExpertPanel not found for affiliation id, possibly related to GT-83', [
                'gcep_id' => $gcepId,
                'curation_uuid' => $this->curation->uuid ?? null,
                'gdm_uuid' => $this->gciMessage->uuid ?? null,
            ]);
        }

        return $expertPanel;
    }

    private function findMoi(): ?ModeOfInheritance
    {
        $moi = $this->gciMessage->moi ? ModeOfInheritance::findByHpId($this->gciMessage->moi) : null;

        if (!$moi) {
            Log::warning('GCI sync: Mode of inheritance not found', [
                'moi' => $this->gciMessage->moi,
                'curation_uuid' => $this->curation->uuid ?? null,
                'gdm_uuid' => $this->gciMessage->uuid ?? null,
            ]);
        }

        return $moi;
    }

    private function addStatus()
    {
        if ($this->shouldIgnoreStatus($this->gciMessage->getStatus())) {
            return;
        }

        AddStatus::dispatchSync(
            $this->curation,
            $this->statusMap->get($this->gciMessage->status),
            $this->gciMessage->statusDate
        );
    }

    /**
     * gene_validity_events message sets status to 'gdm_transfered' and 'disease_changed'
     * for those two event types.  We don't have to set the curation status to either of those
     * because they are really event types.
     */
    private function shouldIgnoreStatus(string $status): bool
    {
        return $status == 'gdm_transferred' || $status == 'disease_changed';
    }
    

    private function addClassification()
    {
        try {
            AddClassification::dispatch(
                $this->curation,
                $this->classificationMap->get($this->gciMessage->classification),
                $this->gciMessage->statusDate
            );
        } catch (GciSyncException $e) {
            report($e);
        }
    }
}

