@php
    $recorded = $rental->agreement_snapshot ?? [];
    $recordedTerms = $recorded['terms'] ?? [];
    $recordedPricing = $recorded['pricing'] ?? null;
    $quote = $recordedPricing['application_pricing'] ?? null;
    $agreementStatus = match(true) {
        $rental->customer_accepted_at !== null => 'Accepted · '.ucwords(str_replace('_',' ',$rental->status)),
        $rental->status === 'awaiting_acceptance' => 'Awaiting Acceptance',
        default => ucwords(str_replace('_',' ',$rental->status)),
    };
    $dateLabel = static function (mixed $value): string {
        if (!is_string($value)) { return 'Not recorded'; }
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value)) { return $value; }
        try {
            $date = \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', $value);
            return $date->format('Y-m-d') === $value ? $date->format('d F Y') : $value;
        }
        catch (\Throwable) { return $value; }
    };
@endphp
<article class="agreement-document" data-agreement-document aria-label="Recorded digital tenancy agreement">
    <header class="agreement-document-header">
        <p class="agreement-brand">SmartRental</p>
        <h2 class="agreement-title">DIGITAL TENANCY AGREEMENT</h2>
        <p class="agreement-subtitle">Residential rental · Recorded agreement</p>
        <div class="agreement-meta"><span>Status: <strong>{{ $agreementStatus }}</strong></span><span>Issued: {{ $rental->agreement_created_at?->format('d F Y') ?? 'Not recorded' }}</span></div>
        <p class="agreement-reference">Agreement reference: {{ $rental->agreement_reference ?? 'Not recorded' }}</p>
    </header>
    <section class="agreement-section"><h3><span>01.</span> Parties to the Agreement</h3>
        <div class="agreement-parties"><div><h4>Landlord</h4><p>{{ $recorded['landlord']['name'] ?? 'Not recorded' }}</p></div><div><h4>Tenant</h4><p>{{ $recorded['customer']['name'] ?? 'Not recorded' }}</p></div></div>
    </section>
    <section class="agreement-section"><h3><span>02.</span> Property Information</h3><p class="fw-semibold">{{ $recorded['property']['title'] ?? 'Not recorded' }}</p><p>{{ implode(', ', array_filter(array_intersect_key($recorded['property'] ?? [], array_flip(['address','postcode','city','state'])), fn($value)=>$value !== null && $value !== '')) ?: 'Address not recorded' }}</p>
        @if(isset($recorded['property']['property_type']))<p>Property type: {{ $recorded['property']['property_type'] }}</p>@endif
        <p>Agreed occupants: {{ $recorded['occupants'] ?? 'Not recorded' }}</p>
    </section>
    <section class="agreement-section"><h3><span>03.</span> Tenancy Period</h3><dl class="agreement-facts"><div><dt>Commencement date</dt><dd>{{ $dateLabel($recordedTerms['start_date'] ?? null) }}</dd></div><div><dt>Expiry date</dt><dd>{{ $dateLabel($recordedTerms['end_date'] ?? null) }}</dd></div><div><dt>Rental duration</dt><dd>{{ $recordedTerms['duration_months'] ?? 'Not recorded' }}{{ isset($recordedTerms['duration_months']) ? ' months' : '' }}</dd></div></dl></section>
    <section class="agreement-section"><h3><span>04.</span> Rental Amount and Payment Terms</h3><p class="agreement-monthly">{{ $recordedTerms['currency'] ?? 'MYR' }} {{ $recordedTerms['monthly_rent'] ?? 'Not recorded' }} <span>agreed monthly rental</span></p>
        <dl class="agreement-facts"><div><dt>Payment frequency</dt><dd>{{ $recordedTerms['payment_frequency'] ?? 'Not recorded' }}</dd></div><div><dt>Monthly due day</dt><dd>{{ $recordedTerms['payment_due_day'] ?? 'Not recorded' }}</dd></div><div><dt>First payment due date</dt><dd>{{ $dateLabel($recordedTerms['first_payment_due_date'] ?? null) }}</dd></div><div><dt>Total contractual rental</dt><dd>{{ $recordedTerms['currency'] ?? 'MYR' }} {{ $recordedTerms['total_contractual_rent'] ?? 'Not recorded' }}</dd></div></dl>
        <p class="agreement-note">The total contractual rental is not payable upfront. Rental is charged monthly; this document does not represent a current outstanding bill.</p>
        <h4>Monthly rental schedule</h4><div class="agreement-schedule"><table><caption class="visually-hidden">Recorded monthly rental schedule</caption><thead><tr><th scope="col">Month</th><th scope="col">Rental period (inclusive)</th><th scope="col">Due date</th><th scope="col">Amount</th></tr></thead><tbody>@forelse($recordedTerms['schedule'] ?? [] as $payment)<tr><td>{{ $payment['billing_sequence'] ?? 'Not recorded' }}</td><td><span>{{ $dateLabel($payment['period_start'] ?? null) }}</span><span class="d-block">to {{ $dateLabel($payment['period_end'] ?? null) }}</span></td><td>{{ $dateLabel($payment['due_date'] ?? null) }}</td><td>{{ $payment['currency'] ?? $recordedTerms['currency'] ?? 'MYR' }} {{ $payment['amount_due'] ?? 'Not recorded' }}</td></tr>@empty<tr><td colspan="4">No monthly schedule was recorded in this snapshot.</td></tr>@endforelse</tbody></table></div>
    </section>
    <section class="agreement-section"><h3><span>05.</span> Rental Pricing Breakdown</h3>
        @if($quote)
            <p class="fw-semibold">{{ ($quote['pricing_type'] ?? null) === 'per_pax' ? 'Per Pax pricing' : (($quote['pricing_type'] ?? null) === 'fixed' ? 'Fixed Price per tenancy' : 'Recorded pricing') }}</p>
            <dl class="agreement-facts"><div><dt>Recorded base rental</dt><dd>MYR {{ $quote['base_amount'] ?? 'Not recorded' }} {{ ($quote['pricing_type'] ?? null) === 'per_pax' ? 'per pax' : 'fixed' }}</dd></div><div><dt>Recorded occupants</dt><dd>{{ $quote['occupants'] ?? $recorded['occupants'] ?? 'Not recorded' }}</dd></div><div><dt>Quoted monthly rental</dt><dd>MYR {{ $quote['monthly_rent'] ?? 'Not recorded' }}</dd></div><div><dt>Quoted duration / contractual total</dt><dd>{{ $quote['duration_months'] ?? 'Not recorded' }} months / MYR {{ $quote['total_contractual_rent'] ?? 'Not recorded' }}</dd></div><div><dt>Final agreed monthly rental</dt><dd>MYR {{ $recordedPricing['final_monthly_rent'] ?? $recordedTerms['monthly_rent'] ?? 'Not recorded' }}</dd></div></dl>
            @if($recordedPricing['negotiated'] ?? false)<p>Negotiated change from application quote. The final agreed monthly rental is the tenancy total.</p>@endif
        @else<p>A pricing breakdown was not recorded for this historical agreement. No missing pricing terms have been reconstructed.</p>@endif
    </section>
    <section class="agreement-section"><h3><span>06.</span> Terms and Conditions</h3><h4>Recorded rental terms</h4>
        @forelse($recorded['conditions'] ?? [] as $condition)<p class="agreement-clause">@unless(preg_match('/\A\s*(?:\d+[.)]|\(?[a-zA-Z]\))/', $condition))<span class="agreement-clause-number">06.{{ $loop->iteration }}</span> @endunless<span class="agreement-recorded-clause">{{ $condition }}</span></p>@empty<p>No additional rental terms were recorded.</p>@endforelse
        <h4>Agreed property rules</h4><dl class="agreement-rules">@forelse($recorded['rules'] ?? [] as $key=>$value)<div><dt>{{ ucfirst(str_replace('_',' ',$key)) }}</dt><dd>{{ is_bool($value) ? ($value ? 'Yes' : 'No') : ($value ?? 'Not specified') }}</dd></div>@empty<div><dd>No additional property rules were provided.</dd></div>@endforelse</dl>
    </section>
    <section class="agreement-section agreement-acknowledgement"><h3><span>07.</span> Electronic Acknowledgement</h3><dl class="agreement-facts"><div><dt>Agreement status</dt><dd>{{ $agreementStatus }}</dd></div><div><dt>Tenant acknowledgement</dt><dd>{{ $rental->customer_accepted_at ? 'Recorded' : 'Not recorded' }}</dd></div><div><dt>Accepted date and time</dt><dd>{{ $rental->customer_accepted_at?->format('d F Y, H:i T') ?? 'Not accepted' }}</dd></div><div><dt>Recorded agreement version</dt><dd class="text-break">{{ $rental->agreement_version ?? $recorded['version'] ?? 'Not recorded' }}</dd></div><div><dt>Accepted version</dt><dd class="text-break">{{ $rental->accepted_agreement_version ?? 'Not accepted' }}</dd></div><div><dt>Activated</dt><dd>{{ $rental->activated_at?->format('d F Y, H:i T') ?? 'Not activated' }}</dd></div></dl>
        @if($rental->declined_at)<p>Declined: {{ $rental->declined_at->format('d F Y, H:i T') }}</p><p>{{ $rental->decline_reason }}</p>@endif
        <p class="agreement-note">Digital acceptance records electronic acknowledgement only. It is not a legally certified digital signature or a stamped tenancy agreement. No payment is collected or automatic deduction authorized by accepting.</p>
    </section>
    <footer class="agreement-document-footer"><p>Recorded agreement details · Reference: {{ $rental->agreement_reference ?? 'Not recorded' }}</p><p>Snapshot version: {{ $recorded['version'] ?? 'Not recorded' }}</p></footer>
</article>
@pushOnce('scripts','agreement-print')<script src="{{ asset('js/agreement-print.js') }}" defer></script>@endPushOnce


