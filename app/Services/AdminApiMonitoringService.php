<?php

namespace App\Services;

use App\Models\ApiUsageLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

class AdminApiMonitoringService
{
    public function available(): bool
    {
        return Schema::hasTable('api_usage_logs');
    }

    public function query(AnalyticsPeriod $period): Builder
    {
        return $period->apply(ApiUsageLog::query(), 'requested_at');
    }

    public function overview(AnalyticsPeriod $period): array
    {
        $query = $this->query($period);
        $outbound = (clone $query)->where('operation', '!=', 'payment_callback');
        $statistics = (clone $outbound)->selectRaw("
            COUNT(*) AS recorded, SUM(CASE WHEN outcome = 'success' THEN 1 ELSE 0 END) AS successful,
            AVG(duration_ms) AS average_ms, MIN(duration_ms) AS fastest_ms, MAX(duration_ms) AS slowest_ms,
            SUM(CASE WHEN outcome = 'timeout' THEN 1 ELSE 0 END) AS timeouts,
            SUM(CASE WHEN outcome = 'rate_limited' THEN 1 ELSE 0 END) AS rate_limits,
            SUM(CASE WHEN operation IN ('chat_completion', 'grounded_search') THEN 1 ELSE 0 END) AS ai
        ")->first();
        $tokens = (clone $outbound)->where('provider', 'deepseek')->selectRaw('
            COUNT(*) AS requests, COUNT(total_tokens) AS samples,
            COUNT(CASE WHEN input_tokens IS NOT NULL OR output_tokens IS NOT NULL OR total_tokens IS NOT NULL THEN 1 END) AS covered,
            SUM(input_tokens) AS input, SUM(output_tokens) AS output, SUM(total_tokens) AS total, AVG(total_tokens) AS average
        ')->first();
        $providers = (clone $outbound)->selectRaw("
            provider, COUNT(*) AS recorded, SUM(CASE WHEN outcome = 'success' THEN 1 ELSE 0 END) AS successful,
            AVG(duration_ms) AS average_ms, MAX(requested_at) AS last_activity
        ")->groupBy('provider')->get()->keyBy('provider');

        $recentOutcomes = [];
        foreach ($providers->keys() as $provider) {
            $recentOutcomes[$provider] = (clone $outbound)->where('provider', $provider)
                ->latest('requested_at')->orderByDesc('id')->value('outcome');
        }

        $driver = $outbound->getConnection()->getDriverName();
        $daily = $period->start !== null && $period->start->diffInDays($period->end) <= 45;
        $format = $daily ? '%Y-%m-%d' : '%Y-%m';
        $bucket = $driver === 'sqlite'
            ? "strftime('$format', requested_at, '+8 hours')"
            : "DATE_FORMAT(DATE_ADD(requested_at, INTERVAL 8 HOUR), '$format')";
        $trend = (clone $outbound)->selectRaw("
            $bucket AS bucket, COUNT(*) AS recorded,
            SUM(CASE WHEN outcome = 'success' THEN 1 ELSE 0 END) AS successful,
            SUM(input_tokens) AS input_tokens, SUM(output_tokens) AS output_tokens
        ")->groupBy('bucket')->orderByDesc('bucket')->limit(120)->get()->reverse()->values();

        return [
            'statistics' => $statistics,
            'tokens' => $tokens,
            'providers' => $providers,
            'recentOutcomes' => $recentOutcomes,
            'trend' => $trend,
            'pathways' => (clone $outbound)->whereIn('operation', ApiUsageRecorder::AI_OPERATIONS)
                ->selectRaw('operation, COUNT(*) AS recorded')->groupBy('operation')->pluck('recorded', 'operation'),
            'callbacks' => (clone $query)->where('operation', 'payment_callback')
                ->selectRaw('outcome, COUNT(*) AS recorded')->groupBy('outcome')->pluck('recorded', 'outcome'),
        ];
    }
}
