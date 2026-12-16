@extends('layouts.app')
@section('title', 'Find your next home')
@section('content')
<div class="home-marketplace">
    <section class="home-hero" aria-labelledby="home-title">
        <div class="home-hero-copy">
            <h1 id="home-title">Your next home.<br>A better everyday life.</h1>
            <p>Find a rental that fits your budget, your routine and you.</p>
        </div>
    </section>

    <section class="home-search" aria-labelledby="home-search-title">
        <div class="d-flex justify-content-between align-items-center gap-2 mb-3">
            <h2 class="h5 mb-0" id="home-search-title">Find a place to rent</h2>
        </div>
        <form method="GET" action="{{ route('properties.index') }}" role="search" aria-label="Find rental properties">
            <input type="hidden" name="preference_mode" value="strict">
            <div class="home-search-main">
                <div class="home-search-field">
                    <label class="visually-hidden" for="home-location">Property name, city, state or address</label>
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6.5"/><path d="m16 16 4 4"/></svg>
                    <input class="form-control" id="home-location" type="search" name="q" maxlength="120" placeholder="Search a city, area or property name" autocomplete="off">
                </div>
                <button class="btn btn-primary home-search-button" type="submit">Search Properties <span aria-hidden="true">→</span></button>
            </div>
            <div class="row g-3 mt-1">
                <div class="col-sm-6 col-md-4"><label class="form-label" for="home-type">Property type</label><select class="form-select" id="home-type" name="property_type"><option value="">All property types</option>@foreach(\App\Models\Property::TYPES as $type)<option value="{{ $type }}">{{ ucfirst($type) }}</option>@endforeach</select></div>
                <div class="col-sm-6 col-md-4"><label class="form-label" for="home-budget">Monthly budget (RM)</label><input class="form-control" id="home-budget" name="max_rent" type="number" min="0" max="99999999.99" step="0.01" placeholder="Any budget"></div>
                <div class="col-sm-12 col-md-4"><label class="form-label" for="home-people">Number of occupants</label><input class="form-control" id="home-people" name="occupants" type="number" min="1" max="1000" value="1"></div>
            </div>
            <div class="home-search-foot"><span>Budget applies to the monthly rent for your group.</span><a href="{{ route('properties.index') }}">Browse all properties</a></div>
        </form>
    </section>

    <section class="home-intro" aria-labelledby="home-intro-title">
        <div class="home-section-heading"><div><h2 class="h3 mb-0" id="home-intro-title">Explore SmartRental</h2></div><a class="btn btn-outline-primary" href="{{ route('properties.index') }}">Explore Rentals</a></div>
        <div class="row g-3 mt-1">
            @foreach([['Find your everyday fit', 'Compare rental prices, house rules and availability in one place.'], ['Explore the neighbourhood', 'Use nearby facilities and Liveability Scores to help compare your options.'], ['Keep your rental together', 'Manage applications, agreements, monthly bills and messages from your workspace.']] as [$heading, $description])
            <div class="col-md-4"><article class="home-feature h-100"><h3 class="h5">{{ $heading }}</h3><p class="text-secondary mb-0">{{ $description }}</p></article></div>
            @endforeach
        </div>
    </section>

    <section class="home-account-callout">
        @auth
            <div><h2 class="h4 mb-2">Welcome back, {{ \Illuminate\Support\Str::before(auth()->user()->name, ' ') }}.</h2><p class="text-secondary mb-0">Pick up where you left off in your rental workspace.</p></div>
            <a class="btn btn-primary" href="{{ route('dashboard') }}">Go to your dashboard</a>
        @else
            <div><h2 class="h4 mb-2">Your rental journey starts here.</h2><p class="text-secondary mb-0">Looking for a home or listing one? There’s a place for you at SmartRental.</p></div>
            <div class="d-flex flex-wrap gap-2"><a class="btn btn-primary" href="{{ route('register') }}">Create an account</a><a class="btn btn-outline-secondary" href="{{ route('login') }}">Log in</a></div>
        @endauth
    </section>
</div>
@endsection
