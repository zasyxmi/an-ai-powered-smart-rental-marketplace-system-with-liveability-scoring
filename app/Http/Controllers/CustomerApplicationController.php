<?php

namespace App\Http\Controllers;

use App\Models\RentalApplication;
use App\Notifications\RentalApplicationAlert;
use App\Services\ApplicationConversationService;
use App\Services\RentalApplicationNotificationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CustomerApplicationController extends Controller
{
    private function owned(Request $request): Builder
    {
        return RentalApplication::whereHas('tenantProfile', fn (Builder $profile): Builder => $profile->where('user_id', $request->user()->id))
            ->with(['property' => fn ($property) => $property->publiclyListed()->select(['id', 'title', 'city', 'state', 'monthly_rent', 'pricing_type'])->with(['images' => fn ($images) => $images->orderBy('sort_order')->orderBy('id')->limit(1)])]);
    }

    public function index(Request $request): View
    {
        $filters = $request->validate(['status' => ['nullable', Rule::in(['pending', 'approved', 'rejected'])], 'page' => ['nullable', 'integer', 'min:1', 'max:100000']]);
        $base = $this->owned($request);
        $counts = (clone $base)->withoutEagerLoads()->selectRaw('status, COUNT(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');
        $total = $counts->sum();
        if (! empty($filters['status'])) {
            $base->where('status', $filters['status']);
        }
        $applications = $base->orderByDesc('created_at')->orderByDesc('id')->paginate(15)->appends($filters);
        $unreadDecisions = app(RentalApplicationNotificationService::class)->visible($request->user())
            ->where('type', RentalApplicationAlert::class)->whereNull('read_at')->whereIn('data->event', ['approved', 'rejected'])
            ->whereIn('data->application_id', $applications->modelKeys())->pluck('data')->map(fn ($data) => $data['application_id'])->all();

        return view('customer.applications.index', compact('applications', 'counts', 'total', 'filters', 'unreadDecisions'));
    }

    public function show(Request $request, int $application): View
    {
        $application = $this->owned($request)->findOrFail($application);
        app(RentalApplicationNotificationService::class)->markSeen($request->user(), [$application->id]);
        $chatEntry = app(ApplicationConversationService::class)->entry($request->user(), $application);

        return view('customer.applications.show', compact('application', 'chatEntry'));
    }
}
