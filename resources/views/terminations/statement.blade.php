<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>SmartRental settlement statement</title>
<style>
@page { margin: 20mm; }
body { font: 11pt DejaVu Sans, sans-serif; color: #173c42; }
h1 { margin-bottom: 5px; font-size: 22pt; }
h2 { font-size: 15pt; }
dt { font-weight: bold; }
dd { margin: 0 0 8px; }
</style></head>
<body>
<p>SmartRental</p>
<h1>Tenancy Settlement Statement</h1>
<p>Termination #{{ $record->id }} · Tenancy #{{ $rental->id }}</p>
<p>{{ $rental->agreement_snapshot['property']['title'] ?? $rental->property?->title }}<br>
Tenant: {{ $rental->agreement_snapshot['customer']['name'] ?? $rental->customer?->name }}<br>
Landlord: {{ $rental->agreement_snapshot['landlord']['name'] ?? $rental->landlord?->name }}</p>
<p>Contract: {{ $rental->start_date?->toDateString() }} to {{ $rental->end_date?->toDateString() }}<br>
Effective end: {{ $record->effective_date->toDateString() }}<br>
Handover: {{ $record->handover_date?->toDateString() }}<br>
Finalized: {{ $record->finalized_at->setTimezone('Asia/Kuala_Lumpur')->format('d M Y, H:i') }} MYT<br>
Generated: {{ now('Asia/Kuala_Lumpur')->format('d M Y, H:i') }} MYT</p>
<h2>Settlement balances at generation</h2>
@include('terminations._financial')
@if ($refundState)
<p>External deposit refund: {{ $refundState === 'refund_acknowledge' ? 'Tenant acknowledged receipt' : 'Landlord reported refund' }}.</p>
@endif
<p>This statement summarizes recorded obligations and credits. It is not a payment receipt or evidence of a bank transfer.</p>
</body></html>
