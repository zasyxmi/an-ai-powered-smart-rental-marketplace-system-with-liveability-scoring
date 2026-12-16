<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApiUsageLog;
use App\Services\AdminApiMonitoringService;
use App\Services\AnalyticsPeriod;
use App\Services\ApiUsageRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ApiMonitoringController extends Controller
{
    public function index(Request $request, AdminApiMonitoringService $monitor): View
    {
        Gate::authorize('viewApiMonitoring');
        $section = $request->validate(['section' => ['nullable', Rule::in(['overview', 'ai'])]])['section'] ?? 'overview';
        $period = AnalyticsPeriod::fromRequest($request);
        $available = $monitor->available();
        $data = $available ? $monitor->overview($period) : null;

        return view('admin.api-monitoring.index', compact('available', 'data', 'period', 'section'));
    }

    public function logs(Request $request, AdminApiMonitoringService $monitor): View
    {
        Gate::authorize('viewApiMonitoring');
        $period = AnalyticsPeriod::fromRequest($request);
        $filters = $request->validate([
            'record_id' => ['nullable', 'integer', 'min:1'],
            'provider' => ['nullable', Rule::in(array_keys(ApiUsageRecorder::PROVIDERS))],
            'operation' => ['nullable', Rule::in(array_keys(ApiUsageRecorder::OPERATIONS))],
            'outcome' => ['nullable', Rule::in(ApiUsageRecorder::OUTCOMES)],
            'http_status' => ['nullable', 'integer', 'between:100,599'],
            'environment' => ['nullable', Rule::in(['sandbox'])],
            'min_ms' => ['nullable', 'integer', 'between:0,4294967295'],
            'max_ms' => ['nullable', 'integer', 'between:0,4294967295', Rule::when($request->filled('min_ms'), 'gte:min_ms')],
            'sort' => ['nullable', Rule::in(['newest', 'oldest', 'longest', 'shortest'])],
            'per_page' => ['nullable', 'integer', Rule::in([10, 25, 50])],
            'section' => ['nullable', Rule::in(['errors'])],
        ]);
        $section = $filters['section'] ?? 'logs';
        $available = $monitor->available();
        $records = null;
        $categories = [];

        if ($available) {
            $query = $monitor->query($period);
            if ($section === 'errors') {
                $query->whereNotIn('outcome', ['success', 'callback_acknowledged']);
                $categories = (clone $query)->selectRaw('outcome, COUNT(*) AS recorded')
                    ->groupBy('outcome')->orderByDesc('recorded')->orderBy('outcome')->pluck('recorded', 'outcome')->all();
            }
            if (isset($filters['record_id'])) {
                $query->whereKey((int) $filters['record_id']);
            }
            foreach (['provider', 'operation', 'outcome', 'http_status', 'environment'] as $column) {
                if (isset($filters[$column])) {
                    $query->where($column, $filters[$column]);
                }
            }
            if (isset($filters['min_ms'])) {
                $query->where('duration_ms', '>=', $filters['min_ms']);
            }
            if (isset($filters['max_ms'])) {
                $query->where('duration_ms', '<=', $filters['max_ms']);
            }
            $sort = $filters['sort'] ?? 'newest';
            if (in_array($sort, ['shortest', 'longest'], true)) {
                $query->orderByRaw('duration_ms IS NULL')->orderBy('duration_ms', $sort === 'shortest' ? 'asc' : 'desc');
            }
            $direction = $sort === 'oldest' ? 'asc' : 'desc';
            $records = $query->orderBy('requested_at', $direction)->orderBy('id', $direction)
                ->paginate((int) ($filters['per_page'] ?? 25))->appends($period->filters() + array_filter($filters, static fn ($value): bool => $value !== null));
        }

        return view('admin.api-monitoring.logs', compact('available', 'filters', 'period', 'records', 'section', 'categories'));
    }

    public function show(string $log, AdminApiMonitoringService $monitor): View
    {
        Gate::authorize('viewApiMonitoring');
        abort_unless($monitor->available() && strlen($log) <= 19, 404);
        $record = ApiUsageLog::query()->findOrFail($log);

        return view('admin.api-monitoring.show', compact('record'));
    }
}
