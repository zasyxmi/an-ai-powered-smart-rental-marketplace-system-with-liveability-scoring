<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Rental payment reminder</title></head><body>
<p>Hello {{ $reminder['tenant_name'] }},</p><p>{{ $reminder['message'] }}</p>
<dl><dt>Property</dt><dd>{{ $reminder['property_title'] }}</dd><dt>Rental period</dt><dd>{{ $reminder['period_start'] }} to {{ $reminder['period_end'] }}</dd>
<dt>Outstanding amount</dt><dd>{{ $reminder['currency'] }} {{ $reminder['amount'] }}</dd><dt>Due date</dt><dd>{{ $reminder['due_date'] }} (Asia/Kuala_Lumpur)</dd></dl>
<p><a href="{{ $reminder['url'] }}">Log in to review your Rental Bill</a> and pay manually through ToyyibPay.</p>
<p>If you have already paid, please check your payment verification status. No automatic bank deduction is performed.</p>
<p>Smart Rental Marketplace</p></body></html>
