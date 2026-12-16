@php($statusLabels = ['pending' => ['warning', 'Pending: Waiting for landlord review.'], 'approved' => ['success', 'Approved: Rental application accepted.'], 'rejected' => ['danger', 'Rejected: Rental application not accepted.']])
<span class="badge text-wrap text-bg-{{ $statusLabels[$application->status][0] ?? 'secondary' }}">{{ $statusLabels[$application->status][1] ?? ucfirst($application->status) }}</span>

@if($application->reservation_released_at)<span class="small text-secondary d-block mt-1">Reservation released; you may apply again if slots are available.</span>@endif
