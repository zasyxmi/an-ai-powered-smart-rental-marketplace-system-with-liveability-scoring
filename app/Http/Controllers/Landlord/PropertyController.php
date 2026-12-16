<?php

namespace App\Http\Controllers\Landlord;

use App\Http\Controllers\Controller;
use App\Http\Requests\Landlord\SavePropertyRequest;
use App\Models\Property;
use App\Services\LandlordPropertyService;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PropertyController extends Controller
{
    public function __construct(private LandlordPropertyService $properties) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Property::class);
        $properties = $request->user()->landlordProfile->properties()
            ->with(['images' => fn (HasMany $query): HasMany => $query->orderByDesc('is_cover')->orderBy('sort_order')->orderBy('id')])
            ->orderByDesc('id')->paginate(12);

        return view('landlord.properties.index', compact('properties'));
    }

    public function create(): View
    {
        Gate::authorize('create', Property::class);

        return view('landlord.properties.create', ['property' => new Property, 'types' => SavePropertyRequest::TYPES]);
    }

    public function store(SavePropertyRequest $request): RedirectResponse
    {
        $property = $this->properties->save($request->user(), $request->validated());

        return redirect()->route('landlord.properties.show', $property)->with('status', 'Your property has been published.');
    }

    public function show(Property $property): View
    {
        Gate::authorize('view', $property);
        $property->load(['liveabilityScoreRecord', 'rules', 'images' => fn (HasMany $query): HasMany => $query->orderBy('sort_order')->orderBy('id')]);

        return view('landlord.properties.show', compact('property'));
    }

    public function edit(Property $property): View
    {
        Gate::authorize('update', $property);
        $property->load(['rules', 'images' => fn (HasMany $query): HasMany => $query->orderBy('sort_order')->orderBy('id')]);

        return view('landlord.properties.edit', ['property' => $property, 'types' => SavePropertyRequest::TYPES]);
    }

    public function update(SavePropertyRequest $request, Property $property): RedirectResponse
    {
        $this->properties->save($request->user(), $request->validated(), $property);

        return redirect()->route('landlord.properties.show', $property)->with('status', 'Property and house rules updated.');
    }

    public function destroy(Request $request, Property $property): RedirectResponse
    {
        Gate::authorize('delete', $property);
        $this->properties->setStatus($request->user(), $property, 'archived');

        return redirect()->route('landlord.properties.index')->with('status', 'Property archived. Rental and payment history has been preserved.');
    }

    public function status(Request $request, Property $property): RedirectResponse
    {
        Gate::authorize('update', $property);
        $data = $request->validate(['status' => ['required', Rule::in(Property::OWNER_STATUSES)]]);
        $this->properties->setStatus($request->user(), $property, $data['status']);

        return back()->with('status', 'Listing visibility updated.');
    }

    public function cover(Request $request, Property $property, int $image): RedirectResponse
    {
        Gate::authorize('update', $property);
        $this->properties->setCover($request->user(), $property, $image);

        return back()->with('status', 'Cover image updated.');
    }

    public function removeImage(Request $request, Property $property, int $image): RedirectResponse
    {
        Gate::authorize('update', $property);
        $this->properties->removeImage($request->user(), $property, $image);

        return back()->with('status', 'Image removed.');
    }

    public function reorder(Request $request, Property $property): RedirectResponse
    {
        Gate::authorize('update', $property);
        $data = $request->validate(['image_ids' => ['required', 'array'], 'image_ids.*' => ['required', 'integer', 'distinct']]);
        $this->properties->reorder($request->user(), $property, array_map(intval(...), $data['image_ids']));

        return back()->with('status', 'Image order updated.');
    }
}
