<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AdminAnalyticsService;
use App\Services\AdminAuditService;
use App\Services\AnalyticsPeriod;
use App\Services\Payments\RentalReceiptService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AnalyticsController extends Controller
{
    public const PAGES = ['marketplace' => 'Overview', 'users' => 'Users', 'properties' => 'Properties', 'rentals' => 'Rentals', 'financial' => 'Financial'];

    public const NOTES = [
        'users' => 'Marketplace roles exclude administrators. Registration and engagement counts use recorded event timestamps. Role, verification and suspension totals describe current accounts.',
        'properties' => 'Prices describe current listings. Fixed monthly rent and per-person monthly rates use separate units. Liveability includes matching, current-version recorded scores on a 0–100 scale. Capacity follows the dashboard scope and uses occupied and reserved slots separately.',
        'applications' => 'Approval rate uses recorded approvals and rejections in the decision period. Cohort progress uses applications submitted during the selected period and their recorded milestones to date. Recent cohorts have had less time to convert.',
        'tenancies' => 'Confirmed active requires recorded acceptance and activation. Expiry includes today through day 30 in Malaysia. Agreed rent is the recorded monthly total per tenancy.',
        'financial' => 'Sandbox credits represent demo payments. No actual funds transferred. Expected allocations are recorded calculations and landlord payouts are disabled. Collection uses eligible MYR bills due in the selected period and verified Sandbox credits applied to those bills through generation time, including early payments.',
    ];

    public function index(Request $request, AdminAnalyticsService $analytics, string $type = 'marketplace'): View
    {
        Gate::authorize('viewAnalytics');
        $period = AnalyticsPeriod::fromRequest($request);
        $sections = $analytics->sections($type, $period);

        return view('admin.analytics.index', compact('period', 'type', 'sections'));
    }

    public function reports(Request $request): View
    {
        Gate::authorize('viewAnalytics');
        $period = AnalyticsPeriod::fromRequest($request);

        return view('admin.analytics.reports', compact('period'));
    }

    public function export(Request $request, string $type, string $format, AdminAnalyticsService $analytics, AdminAuditService $audit): Response|StreamedResponse
    {
        Gate::authorize('exportAnalytics');
        $period = AnalyticsPeriod::fromRequest($request);
        abort_unless($audit->available(), 503, 'Report audit storage is unavailable.');
        $sections = $analytics->sections($type, $period);
        $rows = [
            ['Report', AdminAnalyticsService::REPORTS[$type]],
            ['Reporting period', $period->label()],
            ['Generated and current snapshot (MYT)', $period->now->format('Y-m-d H:i:s')],
            ['Scope', 'SmartRental marketplace aggregates'],
            [],
            ['Section', 'Metric or bucket', 'Value'],
        ];
        foreach ($sections as $section => $groups) {
            $rows[] = [AdminAnalyticsService::REPORTS[$section], 'Scope', self::NOTES[$section]];
            foreach ($groups as $group => $metrics) {
                foreach ($metrics as $label => $value) {
                    $rows[] = [$group, $label === '' ? 'Unrecorded' : $label, $value ?? 'Unavailable'];
                }
            }
        }
        abort_if(count($rows) > 1500, 422, 'Report exceeds the 1,500-row limit. Select a shorter period or a single report category.');
        $filename = 'smartrental-'.$type.'-'.$period->now->format('Ymd-His').'.'.$format;
        $headers = ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff'];
        $actor = $request->user();

        if ($format === 'pdf') {
            $document = app('dompdf.wrapper')->setOptions(app(RentalReceiptService::class)->renderingOptions())
                ->setPaper('a4', 'portrait')->loadView('pdf.analytics-report', [
                    'title' => AdminAnalyticsService::REPORTS[$type], 'period' => $period, 'sections' => $sections,
                ]);
            $document->render();
            $dompdf = $document->getDomPDF();
            $canvas = $dompdf->getCanvas();
            $canvas->page_text($canvas->get_width() - 112, $canvas->get_height() - 27, 'Page {PAGE_NUM} of {PAGE_COUNT}',
                $dompdf->getFontMetrics()->getFont('DejaVu Sans'), 8);
            $pdf = $document->output();
            abort_unless(str_starts_with($pdf, '%PDF-'), 503, 'Report could not be generated.');
            $audit->reportGenerated($actor, $type, $format, $period->label());

            return response($pdf, 200, $headers + ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$filename.'"']);
        }

        $stream = fopen('php://memory', 'w+b');
        try {
            foreach ($rows as $row) {
                if (fputcsv($stream, array_map(self::csvCell(...), $row), ',', '"', '') === false) {
                    abort(503, 'Report could not be generated.');
                }
            }
            rewind($stream);
            $audit->reportGenerated($actor, $type, $format, $period->label());
        } catch (\Throwable $error) {
            fclose($stream);

            throw $error;
        }

        return response()->streamDownload(function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, $filename, $headers + ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public static function csvCell(string|int|float $value): string|int|float
    {
        if (! is_string($value)) {
            return $value;
        }

        return preg_match('/\A(?:[\x00-\x1f\x7f]|[\p{Z}\x00-\x20]*[=+@-])/u', $value) ? "'".$value : $value;
    }
}
