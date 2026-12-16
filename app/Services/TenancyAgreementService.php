<?php

namespace App\Services;

use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TenancyAgreementService
{
    public const VERSION = 'monthly-agreement-v3-termination';

    public function __construct(private MonthlyRentalScheduleService $schedules) {}

    public function snapshot(Rental $rental): void
    {
        if ($rental->agreement_snapshot !== null) {
            return;
        }
        abort_unless($rental->status === 'awaiting_acceptance', 409, 'This historical tenancy has no agreement snapshot.');
        $rental->load(['rentalApplication.property.rules', 'landlord', 'customer', 'paymentSchedules']);
        $property = $rental->rentalApplication->property;
        $terms = $this->schedules->build($this->terms($rental));
        $snapshot = ['version' => self::VERSION, 'property' => $property->only(['id', 'title', 'address', 'city', 'state', 'postcode']), 'landlord' => ['id' => $rental->landlord_id, 'name' => $rental->landlord->name], 'customer' => ['id' => $rental->customer_id, 'name' => $rental->customer->name], 'occupants' => $rental->occupied_slots, 'terms' => $terms, 'rules' => $property->rules?->only(['preferred_gender', 'preferred_occupation', 'smoking_allowed', 'pets_allowed', 'visitors_allowed', 'cooking_allowed', 'minimum_stay_months', 'minimum_rental_months', 'additional_rules', 'quiet_environment']) ?? [], 'conditions' => ['Rental is charged monthly. The total contractual amount is not payable upfront.', 'Rental periods use the original start-date anniversaries with shorter months clamped; each period ends the day before the next anniversary. No prorating is applied.', 'Electronic acknowledgement does not authorize automatic payments or bank deductions.']];
        $snapshot['termination'] = ['tenant_departure_cap_months' => 1, 'clause' => TenancyTerminationSettlement::CLAUSE];
        $snapshot['conditions'][] = TenancyTerminationSettlement::CLAUSE;
        if ($rental->pricing_snapshot !== null) {
            $snapshot['pricing'] = $rental->pricing_snapshot;
        }
        $rental->forceFill(['agreement_reference' => (string) Str::uuid(), 'agreement_version' => self::VERSION, 'agreement_snapshot' => $snapshot, 'agreement_hash' => $this->hash($snapshot), 'agreement_created_at' => now()])->save();
    }

    public function hash(array $value): string
    {
        $normalize = function (array $array) use (&$normalize): array {
            if (! array_is_list($array)) {
                ksort($array);
            }foreach ($array as $k => $v) {
                if (is_array($v)) {
                    $array[$k] = $normalize($v);
                }
            }

            return $array;
        };

        return hash('sha256', json_encode($normalize($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function terms(Rental $r): array
    {
        return ['start_date' => $r->start_date?->toDateString(), 'duration_months' => $r->duration_months, 'monthly_rent' => $r->monthly_rent, 'payment_due_day' => $r->payment_due_day, 'first_payment_due_date' => $r->first_payment_due_date?->toDateString()];
    }

    public function decide(User $actor, Rental $rental, array $data): void
    {
        DB::transaction(function () use ($actor, $rental, $data): void {
            $p = Property::whereKey($rental->property_id)->lockForUpdate()->firstOrFail();
            $a = RentalApplication::whereKey($rental->rental_application_id)->lockForUpdate()->firstOrFail();
            $r = Rental::whereKey($rental->id)->lockForUpdate()->firstOrFail();
            $r->load('paymentSchedules');
            abort_unless($actor->role === 'tenant' && $actor->account_status === 'active' && $actor->hasVerifiedEmail() && $r->customer_id === $actor->id && $a->tenantProfile->user_id === $actor->id && $a->property_id === $p->id, 404);
            $fail = function (string $message): never {
                throw ValidationException::withMessages(['agreement' => $message]);
            };
            if ($r->status !== 'awaiting_acceptance') {
                $fail('This agreement has already been decided.');
            }
            if (! $r->agreement_snapshot || ! hash_equals($r->agreement_hash ?? '', $this->hash($r->agreement_snapshot)) || ! hash_equals($r->agreement_hash ?? '', $data['agreement_hash']) || $r->agreement_version !== $data['agreement_version']) {
                $fail('Agreement version is stale or invalid. Reload the agreement.');
            }
            if ($data['decision'] === 'decline') {
                $r->forceFill(['status' => 'declined', 'declined_at' => now(), 'decline_reason' => $data['reason'] ?? null])->save();
                $r->paymentSchedules()->update(['status' => 'cancelled']);
                $a->reservation_released_at = now();
                $a->save();
                app(SlotAvailabilityService::class)->sync($p);

                return;
            }
            $slots = app(SlotAvailabilityService::class);
            $capacity = $slots->sync($p);
            if ($a->status !== 'approved' || $a->reservation_released_at !== null || $r->landlord_id !== $p->landlordProfile->user_id || ! $slots->eligible($p) || $r->occupied_slots !== $a->requested_slots || $r->occupied_slots < 1 || $capacity['reserved'] < $a->requested_slots) {
                $fail('Property or reserved occupants are no longer eligible for activation.');
            }
            if ($p->available_from && $r->start_date->lt($p->available_from)) {
                $fail('The proposed start date is no longer available.');
            }
            if ((int) $r->agreement_snapshot['occupants'] !== $r->occupied_slots
                || (int) $r->agreement_snapshot['property']['id'] !== $p->id
                || (int) $r->agreement_snapshot['landlord']['id'] !== $r->landlord_id
                || (int) $r->agreement_snapshot['customer']['id'] !== $r->customer_id
                || $r->agreement_snapshot['version'] !== $r->agreement_version) {
                $fail('Agreement parties or occupancy changed. Acceptance is blocked.');
            }
            if ($this->hash($r->pricing_snapshot ?? []) !== $this->hash($r->agreement_snapshot['pricing'] ?? [])) {
                $fail('Pricing breakdown changed. Acceptance is blocked.');
            }
            $expected = $this->schedules->build($this->terms($r));
            $actual = $r->paymentSchedules->map(fn ($s) => ['billing_sequence' => $s->billing_sequence, 'period_start' => $s->period_start->toDateString(), 'period_end' => $s->period_end->toDateString(), 'due_date' => $s->due_date->toDateString(), 'amount_due' => $s->amount_due, 'currency' => $s->currency, 'status' => $s->status, 'paid_at' => $s->paid_at])->all();
            if ($this->hash($expected) !== $this->hash($r->agreement_snapshot['terms']) || $this->hash($actual) !== $this->hash($expected['schedule']) || $r->end_date->toDateString() !== $expected['end_date'] || $r->total_contractual_rent !== $expected['total_contractual_rent'] || $r->currency !== 'MYR' || $r->payment_frequency !== 'monthly') {
                $fail('Tenancy terms or payment schedule changed. Acceptance is blocked.');
            }
            $r->forceFill(['status' => 'active', 'customer_accepted_at' => now(), 'activated_at' => now(), 'accepted_agreement_hash' => $r->agreement_hash, 'accepted_agreement_version' => $r->agreement_version])->save();
            $slots->sync($p);
            $r->paymentSchedules()->whereDate('due_date', '<=', today())->update(['status' => 'unpaid']);
        }, 3);
    }
}
