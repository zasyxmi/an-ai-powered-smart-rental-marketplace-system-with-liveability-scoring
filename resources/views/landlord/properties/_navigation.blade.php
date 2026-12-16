
@if ($errors->any())
    <div class="alert alert-danger" role="alert">
        <p class="fw-semibold mb-2">Please check the following:</p>
        <ul class="mb-0">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    </div>
@endif



