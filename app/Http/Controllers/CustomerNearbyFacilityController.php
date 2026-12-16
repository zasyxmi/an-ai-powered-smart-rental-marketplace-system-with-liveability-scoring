<?php

namespace App\Http\Controllers;

use App\Http\Requests\DetectCustomerFacilitiesRequest;
use App\Models\Property;
use App\Services\CustomerNearbyFacilityService;
use Illuminate\Http\JsonResponse;

class CustomerNearbyFacilityController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(DetectCustomerFacilitiesRequest $request, Property $property, CustomerNearbyFacilityService $facilities): JsonResponse
    {
        $property = Property::publiclyListed()->whereKey($property->id)->firstOrFail();
        $coordinates = $property->only(['latitude', 'longitude']);
        $results = $facilities->detect($request->user(), $property, $request->validated('categories'));
        $current = Property::publiclyListed()->whereKey($property->id)->firstOrFail();
        abort_if($coordinates !== $current->only(['latitude', 'longitude']), 409, 'Property location changed. Please search again.');
        $failed = count(array_filter($results, fn (array $result): bool => $result['status'] !== 'success'));
        $allFailed = count(array_filter($results, fn (array $result): bool => $result['status'] === 'failed')) === count($results);

        return response()->json(['html' => view('properties._nearby-results', compact('results', 'failed'))->render()],
            $allFailed ? 502 : 200)->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
