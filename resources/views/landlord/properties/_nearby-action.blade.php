<section class="property-panel mb-4">
    <h2 class="h5">Nearby facilities</h2>
    <p class="text-secondary">Detect facilities around this property's saved coordinates. Each detection makes five Google Places searches and may incur charges. Results appear only after detection.</p>
    @if ($errors->any())
        <div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    @can('update', $property)
        <form method="POST" action="{{ route('landlord.properties.nearby.detect', $property) }}" data-nearby-form>
            @csrf
            <button type="submit" class="btn btn-outline-primary">Detect Nearby Facilities</button>
        </form>
    @endcan
</section>
@pushOnce('scripts', 'nearby-submit')
<script>
document.querySelectorAll('[data-nearby-form]').forEach(form => {
    form.addEventListener('submit', () => {
        const button = form.querySelector('button');
        button.disabled = true;
        button.textContent = 'Detecting nearby facilities…';
    });
});
window.addEventListener('pageshow', () => {
    document.querySelectorAll('[data-nearby-form] button').forEach(button => {
        button.disabled = false;
        button.textContent = 'Detect Nearby Facilities';
    });
});
</script>
@endPushOnce
