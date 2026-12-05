<?php

namespace App\Modules\Ticket\Services;

use App\Modules\Economy\Models\EconomyOrderLine;
use App\Modules\Ticket\Models\TicketTimeEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class TicketTimeEntryProtection
{
    /** The caller locks the worker and entry before a correction or removal. */
    public function blockers(TicketTimeEntry $entry, bool $lock = false): array
    {
        $blockers = [];
        if ($entry->task_id !== null || $entry->type !== 'manual') {
            $blockers[] = 'not_direct_manual_time';
        }
        if ($entry->billing_status !== 'pending' || $entry->timebank_status !== 'pending') {
            $blockers[] = 'time_already_processed';
        }
        if ($entry->allocation()->when($lock, fn ($query) => $query->lockForUpdate())->exists()) {
            $blockers[] = 'financial_allocation_exists';
        }
        if (EconomyOrderLine::query()->whereIn('source_type', array_unique([$entry->getMorphClass(), TicketTimeEntry::class]))
            ->where('source_id', $entry->id)->when($lock, fn ($query) => $query->lockForUpdate())->exists()) {
            $blockers[] = 'financial_order_exists';
        }
        abort_unless(Schema::hasTable('workday_source_allocations') && Schema::hasTable('workday_revisions'),
            503, 'Apply the existing Workday source migrations before enabling time correction.');
        $key = 'ticket:'.$entry->id;
        $referenced = DB::table('workday_source_allocations')->where('source_key', $key)
            ->when($lock, fn ($query) => $query->lockForUpdate())->exists();
        // Historical snapshots may predate the source index.
        if (! $referenced) {
            foreach (DB::table('workday_revisions')->where('snapshot', 'like', '%"'.$key.'"%')->select('snapshot')
                ->when($lock, fn ($query) => $query->lockForUpdate())->cursor() as $revision) {
                $snapshot = json_decode($revision->snapshot, true, flags: JSON_THROW_ON_ERROR);
                foreach ($snapshot['allocations'] ?? [] as $allocation) {
                    if (($allocation['source_key'] ?? null) === $key) {
                        $referenced = true;
                        break 2;
                    }
                }
            }
        }
        if ($referenced) {
            $blockers[] = 'retained_workday_reference';
        }

        return $blockers;
    }
}
