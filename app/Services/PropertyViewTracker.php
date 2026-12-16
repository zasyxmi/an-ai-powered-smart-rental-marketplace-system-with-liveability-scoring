<?php

namespace App\Services;

use App\Models\Property;
use App\Models\PropertyView;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PropertyViewTracker
{
    public const WINDOW_MINUTES = 30;

    public function record(Request $request, Property $property): Property
    {
        $userId = $request->user()?->id;
        $visitor = null;
        if ($userId === null) {
            $token = $request->session()->get('property_view_token');
            if (! is_string($token)) {
                $token = Str::random(40);
                $request->session()->put('property_view_token', $token);
            }
            $visitor = hash('sha256', $token);
        }

        return DB::transaction(function () use ($property, $userId, $visitor): Property {
            $current = Property::publiclyListed()->whereKey($property->id)->lockForUpdate()->firstOrFail();
            $views = $current->views()->where('viewed_at', '>', now()->subMinutes(self::WINDOW_MINUTES));
            if ($userId !== null) {
                $views->where('user_id', $userId);
            } else {
                $views->whereNull('user_id')->where('session_id', $visitor);
            }
            if (! $views->exists()) {
                $view = new PropertyView;
                $view->forceFill(['user_id' => $userId, 'session_id' => $visitor, 'ip_address' => null, 'user_agent' => null, 'viewed_at' => now()]);
                $current->views()->save($view);
                $current->increment('view_count');
            }

            return $current;
        });
    }
}
