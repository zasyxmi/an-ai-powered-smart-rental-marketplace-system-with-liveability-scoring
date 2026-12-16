@php($photo = $rental->property?->images->first())
<article class="card tenant-rental-card h-100">
    <img class="tenant-rental-image {{ $photo ? '' : 'is-placeholder' }}" src="{{ $photo?->displayUrl() ?? asset('images/development/room.svg') }}" alt="{{ $rental->agreement_snapshot['property']['title'] ?? $rental->property?->title ?? 'Rental property' }}" loading="lazy">
    <div class="card-body d-flex flex-column gap-2">
        <span class="badge text-bg-{{ $rental->status === 'active' ? 'success' : 'secondary' }} align-self-start">{{ ucwords(str_replace('_', ' ', $rental->status)) }}</span>
        <h3 class="h5 mb-0">{{ $rental->agreement_snapshot['property']['title'] ?? $rental->property?->title ?? 'Rental property' }}</h3>
        <p class="small text-secondary mb-0">{{ $rental->agreement_snapshot['property']['address'] ?? $rental->property?->address }} {{ $rental->agreement_snapshot['property']['city'] ?? $rental->property?->city }}</p>
        <p class="fw-semibold mb-0">{{ $rental->currency ?? 'MYR' }} {{ $rental->agreement_snapshot['terms']['monthly_rent'] ?? $rental->monthly_rent }} / month</p>
        <p class="small text-secondary">{{ $rental->start_date?->format('d M Y') ?? 'Not recorded' }} – {{ $rental->end_date?->format('d M Y') ?? 'Not recorded' }}</p>
        <div class="d-flex flex-wrap gap-2 mt-auto"><a class="btn btn-outline-primary" href="{{ route('tenant.tenancies.show', $rental) }}">View My Tenancy</a>
            @if($rental->agreement_snapshot || $rental->status === 'awaiting_acceptance')<a class="btn btn-outline-secondary" href="{{ route('agreements.show', $rental) }}">{{ $rental->status === 'awaiting_acceptance' ? 'Review Agreement' : 'View Agreement' }}</a>@endif
        </div>
    </div>
</article>
