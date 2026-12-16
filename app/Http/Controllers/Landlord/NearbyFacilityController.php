<?php

namespace App\Http\Controllers\Landlord;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Services\NearbyFacilityDetectionService;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class NearbyFacilityController extends Controller
{
    public function __invoke(Request $request, Property $property, NearbyFacilityDetectionService $detection): Response|RedirectResponse
    {
        Gate::authorize('update', $property);
        try {
            $results = $detection->detect($request->user(), $property);
        } catch (QueryException $exception) {
            Log::error('Nearby facility persistence failed.', ['property_id' => $property->id, 'sqlstate' => $exception->getCode()]);

            return redirect()->route('landlord.properties.show', $property)
                ->withErrors(['facilities' => 'Nearby facilities could not be saved. Existing facilities were preserved. Please try again later or contact the administrator.']);
        }
        $failed = count(array_filter($results, fn (array $result): bool => $result['status'] === 'failed'));

        return response()->view('landlord.properties.nearby', compact('property', 'results', 'failed'), $failed === count($results) ? 502 : 200)
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
