@if($pricing)
<div class="small border rounded p-2 my-2"><strong>{{ $pricing['pricing_type'] === 'per_pax' ? 'Per Pax pricing' : 'Fixed Price per tenancy' }}</strong><p class="mb-1">Base rental: MYR {{ $pricing['base_amount'] }} {{ $pricing['pricing_type'] === 'per_pax' ? 'per pax' : 'fixed' }} | Occupants: {{ $pricing['occupants'] }}</p><p class="mb-0">Quoted monthly rental: MYR {{ $pricing['monthly_rent'] }} | {{ $pricing['duration_months'] }} months | Contractual total: MYR {{ $pricing['total_contractual_rent'] }} (not payable upfront)</p></div>
@endif
