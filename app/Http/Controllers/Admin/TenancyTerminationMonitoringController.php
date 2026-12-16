<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TenancyTermination;
use App\Services\AnalyticsPeriod;
use App\Services\TenancyTerminationSettlement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TenancyTerminationMonitoringController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('monitorTerminations');
        $period = AnalyticsPeriod::fromRequest($request);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(TenancyTermination::STATUSES))],
            'type' => ['nullable', Rule::in(array_keys(TenancyTermination::TYPES))],
            'tenancy' => ['nullable', 'integer', 'min:1'],
            'property' => ['nullable', 'integer', 'min:1'],
            'tenant' => ['nullable', 'integer', 'min:1'],
            'landlord' => ['nullable', 'integer', 'min:1'],
            'initiator' => ['nullable', Rule::in(['tenant', 'landlord'])],
            'settlement' => ['nullable', Rule::in(['recorded', 'pending'])],
            'sort' => ['nullable', Rule::in(['newest', 'oldest'])],
        ]);
        $available = Schema::hasTable('tenancy_terminations');
        $records = null;
        $counts = [];
        if ($available) {
            $query = $period->apply(TenancyTermination::query(), 'created_at');
            $counts = (clone $query)->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status')->all();
            foreach (['status', 'type', 'tenancy'] as $field) {
                if (isset($filters[$field])) {
                    $query->where($field === 'tenancy' ? 'rental_id' : $field, $filters[$field]);
                }
            }
            foreach (['property' => 'property_id', 'tenant' => 'customer_id', 'landlord' => 'landlord_id'] as $filter => $column) {
                if (isset($filters[$filter])) {
                    $query->whereHas('rental', fn (Builder $rental) => $rental->where($column, $filters[$filter]));
                }
            }
            if (isset($filters['initiator'])) {
                $column = $filters['initiator'] === 'tenant' ? 'rentals.customer_id' : 'rentals.landlord_id';
                $query->whereHas('rental', fn (Builder $rental) => $rental->whereColumn($column, 'tenancy_terminations.initiator_id'));
            }
            if (isset($filters['settlement'])) {
                $query->where('finalized_at', $filters['settlement'] === 'recorded' ? '!=' : '=', null);
            }
            $direction = ($filters['sort'] ?? '') === 'oldest' ? 'asc' : 'desc';
            $records = $query->with(['rental.property', 'rental.customer:id,name', 'rental.landlord:id,name'])
                ->orderBy('created_at', $direction)->orderBy('id', $direction)->paginate(20)->appends($period->filters() + $filters);
        }

        return view('terminations.admin-index', compact('records', 'counts', 'period', 'filters', 'available'));
    }

    public function show(int $termination, TenancyTerminationSettlement $settlements): View
    {
        Gate::authorize('monitorTerminations');
        abort_unless(Schema::hasTable('tenancy_terminations'), 404);
        $record = TenancyTermination::with(['rental.property', 'rental.customer:id,name', 'rental.landlord:id,name'])->findOrFail($termination);
        $rental = $record->rental;

        return view('terminations.show', [
            'record' => $record, 'rental' => $rental, 'admin' => true, 'ready' => false,
            'events' => DB::table('tenancy_termination_events')->where('termination_id', $record->id)->latest('id')->paginate(20),
            'current' => $settlements->calculate($rental, $record), 'refundState' => $record->finalized_at ? $record->refundState() : null,
        ]);
    }
}
