<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>SmartRental Payment Receipt</title>
    <style>
        @page { margin: 36pt 40pt; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 8.5pt; line-height: 1.3; color: #173c42; }
        h1 { font-size: 21pt; letter-spacing: 1pt; margin: 0; color: #1a535c; }
        h2 { font-size: 10pt; color: #1a535c; margin: 9pt 0 5pt; padding-bottom: 4pt; border-bottom: 1pt solid #cde7df; page-break-after: avoid; }
        p { margin: 4pt 0; word-wrap: break-word; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        td, th { padding: 2pt 0; text-align: left; vertical-align: top; word-wrap: break-word; }
        tr { page-break-inside: avoid; }
        .brand { font-size: 16pt; font-weight: bold; color: #1a535c; }
        .muted { color: #48686c; }
        .label { width: 31%; color: #48686c; padding-right: 12pt; }
        .header { border-bottom: 2pt solid #1a535c; padding-bottom: 10pt; }
        .header td { padding: 0; }
        .right { text-align: right; }
        .verified { color: #1a535c; font-weight: bold; margin-top: 5pt; }


        .breakdown th { font-size: 8pt; color: #48686c; border-bottom: 1pt solid #cde7df; padding: 8pt 0; }
        .breakdown td { padding: 8pt 0; border-bottom: 1pt solid #cde7df; }
        .total { background: #1a535c; color: white; padding: 10pt 16pt; margin-top: 10pt; page-break-inside: avoid; }
        .total td { padding: 0; color: white; }
        .total-value { font-size: 19pt; font-weight: bold; }
        .notes { font-size: 8pt; margin-top: 8pt; }
        .footer { margin-top: 12pt; border-top: 1pt solid #cde7df; padding-top: 8pt; font-size: 8pt; page-break-inside: avoid; }
    </style>
</head>
<body>
    <table class="header"><tr><td style="width:38%"><div class="brand">SmartRental</div><p class="muted">Rental Payment Confirmation</p></td><td class="right"><h1>PAYMENT RECEIPT</h1><p class="verified">{{ $receipt['status'] }}</p></td></tr></table>

    <h2>Receipt Details</h2>
    <table><tr><td class="label">Receipt reference</td><td>{{ $receipt['reference'] }}</td></tr><tr><td class="label">Verified payment date</td><td>{{ $receipt['paid_at'] }}</td></tr><tr><td class="label">Transaction reference</td><td>{{ $receipt['transaction_reference'] }}</td></tr></table>
    <h2>Parties &amp; Property</h2>
    <table><tr><td class="label">Recorded tenant / payer</td><td>{{ $receipt['payer'] ?? 'Not recorded in agreement snapshot' }}</td></tr><tr><td class="label">Recorded landlord</td><td>{{ $receipt['landlord'] ?? 'Not recorded in agreement snapshot' }}</td></tr></table>
    <p class="muted">Recorded rental property</p><p><strong>{{ $receipt['property'] ?? 'Property name not recorded in agreement snapshot' }}</strong></p><p>{{ $receipt['address'] ?? 'Address not recorded in agreement snapshot' }}</p>
    <p class="muted">Tenancy reference: {{ $receipt['tenancy_reference'] }}</p>
    <h2>Payment Breakdown</h2>
    <table class="breakdown"><thead><tr><th style="width:70%">Description</th><th class="right">Verified amount ({{ $receipt['currency'] }})</th></tr></thead><tbody><tr><td><strong>Monthly rental payment · Bill #{{ $receipt['bill_reference'] }}</strong><p class="muted">{{ $receipt['period'] }}</p></td><td class="right">{{ $receipt['verified_amount'] }}</td></tr></tbody></table>
    <div class="total"><table><tr><td style="width:55%">TOTAL AMOUNT PAID<br><small>Verified individual transaction</small></td><td class="right total-value">{{ $receipt['currency'] }} {{ $receipt['verified_amount'] }}</td></tr></table></div>
    <table style="margin-top:9pt"><tr><td class="muted" style="width:32%">Agreed monthly rental</td><td style="width:18%">{{ $receipt['monthly_rent'] !== null ? $receipt['currency'].' '.$receipt['monthly_rent'] : 'Not recorded' }}</td><td class="muted" style="width:32%">Rental bill amount</td><td style="width:18%">{{ $receipt['currency'] }} {{ $receipt['bill_amount'] }}</td></tr><tr><td class="muted">Requested transaction amount</td><td>{{ $receipt['currency'] }} {{ $receipt['requested_amount'] }}</td><td class="muted">Remaining bill balance*</td><td>{{ $receipt['currency'] }} {{ $receipt['remaining'] }}</td></tr></table>
    <p class="notes muted">*Balance at receipt generation. This receipt covers this payment only, not the full tenancy contract.</p>
    <p class="notes muted">Payment confirmation</p>
    <p><strong>{{ $receipt['gateway'] }}</strong> · {{ $receipt['method'] }} · {{ $receipt['status'] }}</p>
    @foreach($receipt['limitations'] as $limitation)<p class="notes muted">{{ $limitation }}</p>@endforeach
    <div class="footer">@if($receipt['environment'] === 'sandbox')<p class="muted">Demo Receipt — No actual funds transferred.</p>@endif<p><strong>Thank you for using SmartRental.</strong></p><p>This is a computer-generated receipt. No signature is required. It is not a tax invoice, a certification or confirmation of landlord bank settlement.</p></div>
</body>
</html>

