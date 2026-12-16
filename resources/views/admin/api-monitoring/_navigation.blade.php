<nav class="d-flex flex-wrap gap-2 mb-4" aria-label="API monitoring">
    @foreach (['overview' => 'Overview', 'ai' => 'AI Usage', 'logs' => 'API Usage Logs', 'errors' => 'Recent Errors'] as $tab => $label)
        @php
            $destination = in_array($tab, ['logs', 'errors'], true) ? 'admin.api-monitoring.logs' : 'admin.api-monitoring.index';
            $parameters = in_array($tab, ['ai', 'errors'], true) ? ['section' => $tab] : [];
        @endphp
        <a href="{{ route($destination, $parameters + $period->filters()) }}"
            class="btn btn-sm {{ $section === $tab ? 'btn-primary' : 'btn-outline-secondary' }}"
            @if ($section === $tab) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
