@props(['title', 'subtitle' => null])
<header {{ $attributes->class(['admin-page-header']) }}><div><h1 class="h2 mb-1">{{ $title }}</h1>@if($subtitle)<p class="text-secondary mb-0">{{ $subtitle }}</p>@endif</div>@isset($actions)<div>{{ $actions }}</div>@endisset</header>
