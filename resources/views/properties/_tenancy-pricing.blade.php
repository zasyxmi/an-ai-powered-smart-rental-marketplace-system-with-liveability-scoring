<small class="d-block">
    @if ($pricingTerms)
        @if ($pricingTerms['application_pricing']['pricing_type'] === 'per_pax')
            Application quote: MYR {{ $pricingTerms['application_pricing']['base_amount'] }} x {{ $pricingTerms['application_pricing']['occupants'] }} pax = MYR {{ $pricingTerms['application_pricing']['monthly_rent'] }}.
        @else
            Fixed application quote: MYR {{ $pricingTerms['application_pricing']['monthly_rent'] }} per tenancy for {{ $pricingTerms['application_pricing']['occupants'] }} occupants.
        @endif
        Final agreed monthly total is shown above.
    @else
        Historical agreed amount; no pricing breakdown recorded.
    @endif
</small>
