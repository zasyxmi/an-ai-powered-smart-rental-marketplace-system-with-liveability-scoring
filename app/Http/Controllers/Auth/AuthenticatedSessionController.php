<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\PropertyApplicationRedirect;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    public function create(): View
    {
        return view('auth.login', ['admin' => false]);
    }

    public function createAdmin(): View
    {
        return view('auth.login', ['admin' => true]);
    }

    public function store(LoginRequest $request, PropertyApplicationRedirect $destination): RedirectResponse
    {
        $request->authenticate();
        $request->session()->regenerate();

        $intended = $request->session()->get('url.intended');
        if ($url = $destination->pull($request)) {
            return redirect()->to($url);
        }
        $paymentReturn = route('tenant.payments.return');
        if ($request->user()->role === 'tenant' && is_string($intended)
            && ($intended === $paymentReturn || str_starts_with($intended, $paymentReturn.'?'))) {
            return redirect()->to($intended);
        }

        return redirect()->route('dashboard');
    }

    public function storeAdmin(LoginRequest $request): RedirectResponse
    {
        $request->authenticate(true);
        $request->session()->regenerate();
        $request->session()->forget('url.intended');

        return redirect()->route('admin.dashboard');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $admin = $request->user()->role === 'admin';
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route($admin ? 'admin.login' : 'login')->with('status', 'You have been signed out.');
    }
}
