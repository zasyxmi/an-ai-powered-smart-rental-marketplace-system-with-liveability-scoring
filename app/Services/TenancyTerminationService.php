<?php

namespace App\Services;

use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\TenancyTermination;
use App\Models\User;
use App\Policies\TenancyTerminationPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TenancyTerminationService
{
    public function __construct(
        private TenancyTerminationSettlement $settlements,
        private SlotAvailabilityService $slots,
        private TenancyTerminationPolicy $policy,
        private TenancyTerminationNotifications $notifications,
    ) {}

    public function today(): string
    {
        return CarbonImmutable::now('Asia/Kuala_Lumpur')->toDateString();
    }

    public function eligible(Rental $rental): bool
    {
        return $rental->status === 'active' && $rental->customer_accepted_at && $rental->activated_at
            && $rental->start_date && $rental->end_date && $rental->start_date->lte($rental->end_date) && $rental->currency === 'MYR'
            && $rental->landlord_id && $rental->customer_id;
    }

    public function propose(User $actor, Rental $rental, array $input): TenancyTermination
    {
        return DB::transaction(function () use ($actor, $rental, $input): TenancyTermination {
            [$rental] = $this->lockedRental($rental);
            abort_unless($this->policy->participate($actor, $rental), 404);
            $type = $input['type'];
            $allowed = $actor->role === 'tenant' ? ['tenant_early', 'mutual', 'expiry'] : ['landlord_early', 'mutual', 'expiry', 'abandonment'];
            $this->ensure(in_array($type, $allowed, true), 'This termination type is unavailable to your role.');
            $this->ensure($this->eligible($rental), 'Only an activated tenancy with recorded terms can use this workflow.');
            $this->ensure(! TenancyTermination::where('active_rental_id', $rental->id)->exists(), 'A termination is already in progress.');
            $date = $this->effectiveDate($rental, $type, $input['date']);
            $terms = $this->settlements->terms($rental, $type, []);
            if ($type === 'abandonment') {
                $terms['reported_date'] = $input['date'];
                $terms['notice_record'] = $input['notice'] ?? null;
            }
            $termination = new TenancyTermination;
            $termination->forceFill([
                'rental_id' => $rental->id, 'active_rental_id' => $rental->id, 'initiator_id' => $actor->id,
                'type' => $type, 'reason' => $input['reason'], 'requested_date' => $input['date'], 'effective_date' => $date,
                'status' => $type === 'abandonment' ? 'on_hold' : 'pending_review', 'revision' => 1, 'terms' => $terms,
                $actor->role.'_accepted_at' => $type === 'abandonment' ? null : now(),
            ])->save();
            $this->event($termination, $actor, 'proposed', ['terms' => $terms, 'effective_date' => $date]);

            return $termination;
        }, 3);
    }

    public function transition(User $actor, Rental $rental, int $id, string $action, array $input): TenancyTermination
    {
        return DB::transaction(function () use ($actor, $rental, $id, $action, $input): TenancyTermination {
            [$rental, $property] = $this->lockedRental($rental);
            abort_unless($this->policy->participate($actor, $rental), 404);
            $termination = TenancyTermination::where('rental_id', $rental->id)->lockForUpdate()->findOrFail($id);
            if ($action === 'finalize' && $termination->finalized_at !== null) {
                return $termination;
            }
            $this->ensure($termination->revision === (int) $input['revision'], 'This proposal changed. Open the latest revision and review it again.');
            if (in_array($action, ['refund_report', 'refund_acknowledge'], true)) {
                return $this->refund($actor, $termination, $action);
            }
            $this->ensure($termination->active_rental_id !== null && $this->eligible($rental), 'This workflow is no longer active.');
            $status = $termination->status;
            $acceptance = $actor->role.'_accepted_at';
            $handover = $actor->role.'_handover_at';
            $detail = [];

            switch ($action) {
                case 'revise':
                    $this->ensure($termination->type !== 'abandonment' && in_array($status, ['pending_review', 'awaiting_agreement', 'on_hold'], true), 'This proposal cannot be revised.');
                    $date = $this->effectiveDate($rental, $termination->type, $input['date']);
                    $terms = $actor->role === 'landlord'
                        ? $this->settlements->terms($rental, $termination->type, $input)
                        : array_replace($termination->terms, ['revision_reason' => $input['reason']]);
                    $detail = ['previous_terms' => $termination->terms, 'terms' => $terms, 'previous_effective_date' => $termination->effective_date->toDateString(), 'effective_date' => $date];
                    $termination->forceFill(['terms' => $terms, 'effective_date' => $date, 'revision' => $termination->revision + 1,
                        'status' => 'awaiting_agreement', 'tenant_accepted_at' => null, 'landlord_accepted_at' => null,
                        'handover_date' => null, 'tenant_handover_at' => null, 'landlord_handover_at' => null]);
                    $termination->$acceptance = now();
                    break;
                case 'accept':
                    $this->ensure(in_array($status, ['pending_review', 'awaiting_agreement'], true) && ! $termination->$acceptance, 'There is no new proposal for you to accept.');
                    $this->effectiveDate($rental, $termination->type, $termination->effective_date->toDateString());
                    $termination->$acceptance = now();
                    $termination->status = $termination->effective_date->toDateString() <= $this->today() ? 'awaiting_handover' : 'scheduled';
                    $this->ensure($termination->tenant_accepted_at && $termination->landlord_accepted_at, 'Both participants must accept the same proposal.');
                    break;
                case 'reject':
                    $this->ensure(in_array($status, ['pending_review', 'awaiting_agreement'], true) && ! $termination->$acceptance, 'There is no pending proposal for you to reject.');
                    $termination->forceFill(['status' => 'rejected', 'active_rental_id' => null]);
                    $detail['reason'] = $input['reason'];
                    break;
                case 'cancel':
                    $this->ensure((int) $termination->initiator_id === (int) $actor->id && in_array($status, ['pending_review', 'awaiting_agreement', 'on_hold'], true), 'This proposal cannot be withdrawn by this account.');
                    $termination->forceFill(['status' => 'cancelled', 'active_rental_id' => null]);
                    $detail['reason'] = $input['reason'];
                    break;
                case 'hold':
                    $this->ensure($status !== 'on_hold', 'The proposal is already on hold.');
                    $termination->forceFill(['status' => 'on_hold', 'revision' => $termination->revision + 1,
                        'tenant_accepted_at' => null, 'landlord_accepted_at' => null, 'handover_date' => null,
                        'tenant_handover_at' => null, 'landlord_handover_at' => null]);
                    $detail['reason'] = $input['reason'];
                    break;
                case 'handover':
                    $this->ensure(in_array($status, ['scheduled', 'awaiting_handover'], true) && ! $termination->$handover, 'Handover cannot be confirmed for this proposal.');
                    $date = $input['date'];
                    $this->ensure($date >= $termination->effective_date->toDateString() && $date <= $this->today(), 'Use the actual handover date, on or after the agreed end date.');
                    $this->ensure(! $termination->handover_date || $termination->handover_date->toDateString() === $date, 'The other participant recorded a different date. Put this proposal on hold to resolve it.');
                    $termination->forceFill(['status' => 'awaiting_handover', 'handover_date' => $date, $handover => now()]);
                    $detail = ['date' => $date, 'vacant_possession_confirmed' => true, 'no_continuing_arrangement_confirmed' => true];
                    break;
                case 'finalize':
                    return $this->complete($rental, $property, $termination, $actor);
                default:
                    abort(404);
            }

            $termination->save();
            $detail += ['previous_status' => $status, 'status' => $termination->status];
            $this->event($termination, $actor, $action, $detail);

            return $termination;
        }, 3);
    }

    public function finalizeScheduled(int $id): void
    {
        $rentalId = TenancyTermination::whereKey($id)->value('rental_id');
        if ($rentalId === null) {
            return;
        }
        $snapshot = Rental::findOrFail($rentalId);
        DB::transaction(function () use ($id, $snapshot): void {
            [$rental, $property] = $this->lockedRental($snapshot);
            $termination = TenancyTermination::lockForUpdate()->findOrFail($id);
            if (! $termination->finalized_at && $this->ready($termination)) {
                $this->complete($rental, $property, $termination, null);
            }
        }, 3);
    }

    public function ready(TenancyTermination $termination): bool
    {
        return $termination->status === 'awaiting_handover' && $termination->type !== 'abandonment'
            && $termination->tenant_accepted_at && $termination->landlord_accepted_at
            && $termination->tenant_handover_at && $termination->landlord_handover_at
            && $termination->handover_date && $termination->effective_date->toDateString() <= $this->today()
            && $termination->handover_date->toDateString() <= $this->today();
    }

    private function refund(User $actor, TenancyTermination $termination, string $action): TenancyTermination
    {
        $due = $termination->settlement['deposit_refund_due_minor'] ?? 0;
        $this->ensure($termination->finalized_at !== null && $due > 0, 'There is no recorded deposit refund to acknowledge.');
        $events = DB::table('tenancy_termination_events')->where('termination_id', $termination->id);
        $this->ensure(! (clone $events)->where('event', $action)->exists(), 'This refund action has already been recorded.');
        $reporting = $action === 'refund_report';
        abort_unless($actor->role === ($reporting ? 'landlord' : 'tenant'), 403);
        $this->ensure($reporting || (clone $events)->where('event', 'refund_report')->exists(), 'Wait for the landlord to report the external refund.');
        $this->event($termination, $actor, $action, ['amount_minor' => $due]);

        return $termination;
    }

    private function complete(Rental $rental, Property $property, TenancyTermination $termination, ?User $actor): TenancyTermination
    {
        $this->ensure($this->ready($termination) && $this->eligible($rental) && (int) $termination->active_rental_id === (int) $rental->id,
            'Both participants must accept the current terms and confirm vacant possession before finalization.');
        $before = $this->slots->calculate($property);
        $this->ensure($rental->occupied_slots > 0 && $before['occupied'] >= $rental->occupied_slots, 'Recorded occupancy requires manual review.');
        $rental->setRelation('paymentSchedules', $rental->paymentSchedules()->reorder()->orderBy('id')->lockForUpdate()->with('paymentTransactions')->get());
        $settlement = $this->settlements->calculate($rental, $termination, true);
        $end = $termination->effective_date->toDateString();
        $fields = ['actual_end_date' => $end, 'termination_billing_cutoff' => $end];
        $fields += $termination->type === 'expiry' ? ['status' => 'completed', 'completed_at' => now()] : ['status' => 'terminated', 'terminated_at' => now()];
        $rental->forceFill($fields)->save();
        $after = $this->slots->sync($property, (int) $rental->rental_application_id);
        $this->ensure($rental->occupied_slots === $before['occupied'] - $after['occupied'] && $before['reserved'] === $after['reserved'],
            'Capacity changed unexpectedly. Review occupancy before retrying.');
        $termination->forceFill(['status' => 'completed', 'active_rental_id' => null, 'finalized_at' => now(),
            'released_slots' => $rental->occupied_slots, 'settlement' => $settlement])->save();
        $this->event($termination, $actor, 'finalized', ['released_slots' => $rental->occupied_slots, 'previous_status' => 'awaiting_handover', 'status' => 'completed']);

        return $termination;
    }

    /** @return array{Rental, Property} */
    private function lockedRental(Rental $snapshot): array
    {
        $property = Property::lockForUpdate()->findOrFail($snapshot->property_id);
        $application = RentalApplication::lockForUpdate()->findOrFail($snapshot->rental_application_id);
        $rental = Rental::lockForUpdate()->findOrFail($snapshot->id);
        $this->ensure((int) $rental->property_id === (int) $property->id && (int) $application->property_id === (int) $property->id
            && (int) $rental->rental_application_id === (int) $application->id, 'Tenancy and property records require manual review.');
        $rental->setRelation('rentalApplication', $application);

        return [$rental, $property];
    }

    private function effectiveDate(Rental $rental, string $type, string $date): string
    {
        $end = $rental->end_date->toDateString();
        if ($type === 'expiry') {
            $this->ensure($date === $end, 'Use the recorded contract end date for normal expiry.');

            return $end;
        }
        if ($type === 'abandonment') {
            $this->ensure($date <= $this->today() && $date >= $rental->start_date->toDateString(), 'Use a reported date within the occupied period up to today.');

            return $date;
        }
        $this->ensure($date >= max($this->today(), $rental->start_date->toDateString()) && $date < $end, 'Choose an end date from today within the active term, or use normal expiry.');

        return $date;
    }

    private function event(TenancyTermination $termination, ?User $actor, string $event, array $detail): void
    {
        $eventId = DB::table('tenancy_termination_events')->insertGetId([
            'termination_id' => $termination->id, 'actor_id' => $actor?->id, 'event' => $event,
            'revision' => $termination->revision, 'detail' => json_encode($detail, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
        DB::afterCommit(fn () => $this->notifications->event($termination->id, $eventId, $actor?->id, $event));
    }

    private function ensure(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['termination' => $message]);
        }
    }
}
