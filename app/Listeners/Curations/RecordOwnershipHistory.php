<?php

namespace App\Listeners\Curations;

use App\ExpertPanel;
use App\Events\Curation\Created;
use App\Events\Curation\Updated;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use App\Mail\Curations\TransferNotification;

/**
 * Keeps curation_expert_panel in step with curations.expert_panel_id, so any save
 * that changes the owner records history without a separate write (and Dx message).
 */
class RecordOwnershipHistory
{
    public function handle(Created|Updated $event): void
    {
        $curation = $event->curation;

        if ($event instanceof Created) {
            if ($curation->expert_panel_id) {
                $curation->expertPanels()->attach($curation->expert_panel_id, [
                    'start_date' => $curation->created_at,
                    'end_date' => null,
                ]);
            }
            return;
        }

        $date = $curation->pullOwnershipChangeDate() ?? now();
        if (!$curation->wasChanged('expert_panel_id')) {
            return;
        }

        $previousId = $curation->getOriginal('expert_panel_id');

        if ($previousId) {
            $closed = DB::table('curation_expert_panel')
                ->where('curation_id', $curation->id)
                ->where('expert_panel_id', $previousId)
                ->whereNull('end_date')
                ->update(['end_date' => $date, 'updated_at' => now()]);

            if (!$closed) {
                // Legacy curations (e.g. bulk uploads) may never have had an opening row.
                $curation->expertPanels()->attach($previousId, [
                    'start_date' => $curation->created_at,
                    'end_date' => $date,
                ]);
            }
        }

        if ($curation->expert_panel_id) {
            $curation->expertPanels()->attach($curation->expert_panel_id, [
                'start_date' => $date,
                'end_date' => null,
            ]);
        }

        $previousOwner = $previousId ? ExpertPanel::find($previousId) : null;
        if ($previousOwner) {
            $this->notifyCoordinators($curation, $previousOwner);
        }
    }

    private function notifyCoordinators($curation, ExpertPanel $previousOwner): void
    {
        DB::afterCommit(function () use ($curation, $previousOwner) {
            $newOwner = $curation->expertPanel()->first();
            if (!$newOwner?->hasCoordinators()) {
                return;
            }
            Mail::to($newOwner->coordinators)
                ->cc($previousOwner->coordinators)
                ->send(new TransferNotification($curation->fresh(), $previousOwner));
        });
    }
}
