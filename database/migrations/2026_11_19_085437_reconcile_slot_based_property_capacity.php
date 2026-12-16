<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('rental_applications', 'reservation_released_at')) {
            Schema::table('rental_applications', fn (Blueprint $t) => $t->timestamp('reservation_released_at')->nullable());
        }
        DB::transaction(function (): void {
            foreach (DB::table('properties')->orderBy('id')->lockForUpdate()->get() as $p) {
                $occupied = (int) DB::table('rentals as r')->join('rental_applications as a', 'a.id', '=', 'r.rental_application_id')->where('a.property_id', $p->id)->where('r.status', 'active')->sum('r.occupied_slots');
                $reserved = (int) DB::table('rental_applications as a')->leftJoin('rentals as r', 'r.rental_application_id', '=', 'a.id')->where('a.property_id', $p->id)->where('a.status', 'approved')->whereNull('a.reservation_released_at')->where(fn ($q) => $q->whereNull('r.id')->orWhereNotIn('r.status', ['active', 'declined', 'completed', 'terminated', 'cancelled']))->sum('a.requested_slots');
                if ($p->total_slots < 1 || $occupied + $reserved > $p->total_slots) {
                    throw new RuntimeException('Overcapacity detected for property #'.$p->id.'. No property counters were reconciled.');
                }
                if ($occupied != $p->occupied_slots || $reserved != $p->reserved_slots || $p->status === 'rented') {
                    Log::warning('Reconciling slot projection', ['property_id' => $p->id, 'occupied' => $occupied, 'reserved' => $reserved]);
                }
                $data = ['occupied_slots' => $occupied, 'reserved_slots' => $reserved];
                if (in_array($p->status, ['active', 'full', 'rented'], true)) {
                    $data['status'] = $occupied + $reserved === $p->total_slots ? 'full' : 'active';
                }
                DB::table('properties')->where('id', $p->id)->update($data);
            }
            DB::table('rental_applications')->where('status', 'approved')->whereExists(fn ($q) => $q->selectRaw('1')->from('rentals')->whereColumn('rentals.rental_application_id', 'rental_applications.id')->whereIn('rentals.status', ['declined', 'cancelled', 'completed', 'terminated']))->whereNull('reservation_released_at')->update(['reservation_released_at' => now()]);
        });
    }

    public function down(): void
    { /* Forward-only: preserve released reservation history and tenancy records. */
    }
};
