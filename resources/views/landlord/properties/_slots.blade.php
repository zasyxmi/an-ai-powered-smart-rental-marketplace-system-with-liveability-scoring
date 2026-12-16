<dl class="row g-2 mb-0 text-center slot-summary">
    @foreach (['Total' => $property->total_slots, 'Occupied' => $property->occupied_slots, 'Reserved' => $property->reserved_slots, 'Available' => $property->total_slots - $property->occupied_slots - $property->reserved_slots] as $label => $value)
        <div class="col-3"><dt class="small-muted fw-normal">{{ $label }}</dt><dd class="fw-semibold mb-0">{{ $value }}</dd></div>
    @endforeach
</dl>

<p class="small mt-2 mb-0">Occupancy: <span class="badge text-bg-secondary">{{ $property->total_slots - $property->occupied_slots - $property->reserved_slots > 0 ? 'Available' : 'Full' }}</span></p>
