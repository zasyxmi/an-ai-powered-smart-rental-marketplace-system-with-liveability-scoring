@props(['title', 'description'])
<header {{ $attributes->class('portal-hero') }}>
    <div class="portal-hero-content">
        <h1>{{ $title }}</h1>
        <p>{{ $description }}</p>
        {{ $slot }}
    </div>
</header>
