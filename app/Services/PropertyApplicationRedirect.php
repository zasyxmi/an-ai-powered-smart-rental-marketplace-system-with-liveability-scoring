<?php

namespace App\Services;

use Illuminate\Http\Request;

class PropertyApplicationRedirect
{
    public function pull(Request $request): ?string
    {
        $intended = $request->session()->pull('url.intended');
        if ($request->user()?->role === 'tenant' && is_string($intended)
            && preg_match('~/properties/([1-9][0-9]*)/apply\z~D', $intended, $matches) === 1
            && $intended === route('properties.apply', ['property' => $matches[1]])) {
            return route('properties.apply', ['property' => $matches[1]]);
        }

        return null;
    }
}
