<?php

namespace App\Services;

use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SlotAvailabilityService
{
    /** Application/tenancy rows are authoritative; property counters are a transactionally maintained projection. */
    public function calculate(Property $property): array
    {
        $occupied = (int) Rental::where('status', 'active')->whereHas('rentalApplication', fn ($q) => $q->where('property_id', $property->id))->sum('occupied_slots');
        $reservations = $this->reservations(RentalApplication::where('property_id', $property->id));
        $reserved = (int) (clone $reservations)->sum('requested_slots');
        $invalid = (clone $reservations)->where('requested_slots', '<', 1)->exists() || Rental::where('status', 'active')->whereHas('rentalApplication', fn ($q) => $q->where('property_id', $property->id))->where('occupied_slots', '<', 1)->exists();
        $available = $property->total_slots - $occupied - $reserved;
        if ($invalid || $property->total_slots < 1 || $available < 0) {
            throw ValidationException::withMessages(['capacity' => 'Inconsistent occupancy for property #'.$property->id.'. Reconcile application/tenancy records before continuing.']);
        }

        return ['occupied' => $occupied, 'reserved' => $reserved, 'available' => $available];
    }

    private function reservations(Builder $query): Builder
    {
        return $query->where('rental_applications.status', 'approved')->whereNull('reservation_released_at')->whereDoesntHave('rental', fn ($q) => $q->whereIn('status', ['active', 'declined', 'completed', 'terminated', 'cancelled']));
    }

    /** Read-only aggregate projection: constant query count for a page of properties. */
    public function withOccupancy(Builder $query): Builder
    {
        return $query->withSum(['rentals as actual_occupied' => fn ($rentals) => $rentals->where('rentals.status', 'active')], 'occupied_slots')
            ->withSum(['rentalApplications as actual_reserved' => fn ($applications) => $this->reservations($applications)], 'requested_slots');
    }

    /** Read-only diagnostics using the same invalid-record rules as calculate(). */
    public function withOccupancyDiagnostics(Builder $query): Builder
    {
        return $this->withOccupancy($query)
            ->withExists(['rentals as invalid_occupied' => fn (Builder $rentals): Builder => $rentals->where('rentals.status', 'active')->where('occupied_slots', '<', 1)])
            ->withExists(['rentalApplications as invalid_reservations' => fn (Builder $applications): Builder => $this->reservations($applications)->where('requested_slots', '<', 1)]);
    }

    public function overview(Property $property): array
    {
        $occupied = (int) $property->actual_occupied;
        $reserved = (int) $property->actual_reserved;
        $available = $property->total_slots - $occupied - $reserved;

        return ['occupied' => $occupied, 'reserved' => $reserved, 'available' => $available,
            'inconsistent' => $property->total_slots < 1 || $available < 0 || $occupied < 0 || $reserved < 0];
    }

    /** Call within the same transaction as the lifecycle change; locks the common property row first. */
    public function sync(Property $property, ?int $applicationId = null): array
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Slot synchronization requires a transaction.');
        }
        $locked = Property::whereKey($property->id)->lockForUpdate()->firstOrFail();
        $property->setRawAttributes($locked->getAttributes(), true);
        RentalApplication::where('property_id', $property->id)->when($applicationId !== null, fn ($query) => $query->whereKey($applicationId))->where('status', 'approved')->whereNull('reservation_released_at')->whereHas('rental', fn ($q) => $q->whereIn('status', ['declined', 'completed', 'terminated', 'cancelled']))->update(['reservation_released_at' => now()]);
        $slots = $this->calculate($property);
        $property->occupied_slots = $slots['occupied'];
        $property->reserved_slots = $slots['reserved'];
        if (in_array($property->status, ['active', 'full', 'rented'], true)) {
            $property->status = $slots['available'] === 0 ? 'full' : 'active';
        }
        if ($property->isDirty()) {
            $property->save();
        }

        return $slots;
    }

    public function eligible(Property $property): bool
    {
        return ! $property->isModerationHidden() && in_array($property->status, ['active', 'full'], true) && $property->landlordProfile->user->role === 'landlord' && $property->landlordProfile->user->account_status === 'active' && $property->landlordProfile->user->hasVerifiedEmail();
    }
}
