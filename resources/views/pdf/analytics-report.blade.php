<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8"><title>{{ $title }}</title>
    <style>
        @page { margin: 15mm 16mm; }
        body { font: 10pt DejaVu Sans, sans-serif; color: #173c42; }
        h1, h2, h3 { color: #1a535c; page-break-after: avoid; }
        h1 { font-size: 20pt; margin-top: 7px; }
        h2 { font-size: 14pt; }
        h3 { font-size: 10pt; }
        p { line-height: 1.4; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 11px; table-layout: fixed; }
        thead { display: table-header-group; }
        th, td { text-align: left; padding: 5px 8px; border-bottom: 1px solid #cde7df; word-wrap: break-word; }
        th { background-color: #f7fff7; }
        td:last-child { width: 42%; }
        tr { page-break-inside: avoid; }
    </style>
</head>
<body>
    <strong>SmartRental</strong>
    <h1>{{ $title }}</h1>
    <p>{{ $period->label() }}<br>Generated and snapshot at {{ $period->now->format('d M Y, H:i:s') }} MYT</p>
    <p>Marketplace aggregates for administrator review.</p>
    @foreach($sections as $section=>$groups)
        <h2>{{ \App\Services\AdminAnalyticsService::REPORTS[$section] }}</h2>
        <p>{{ \App\Http\Controllers\Admin\AnalyticsController::NOTES[$section] }}</p>
        @foreach($groups as $group=>$metrics)
            <h3>{{ $group }}</h3>
            @if(count($metrics))
                <table><thead><tr><th>Metric or bucket</th><th>Value</th></tr></thead>
                    <tbody>@foreach($metrics as $label=>$value)<tr><td>{{ $label === '' ? 'Unrecorded' : $label }}</td><td>{{ $value ?? 'Unavailable' }}</td></tr>@endforeach</tbody>
                </table>
            @else <p>No recorded data in this group.</p>@endif
        @endforeach
    @endforeach
</body>
</html>
