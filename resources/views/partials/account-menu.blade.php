<div class="dropdown">
    <button class="btn btn-outline-secondary dropdown-toggle d-flex align-items-center gap-2" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="My Account">
        <x-avatar :user="auth()->user()" :size="30"/><span class="d-none d-sm-inline text-truncate" style="max-width:10rem">{{ \Illuminate\Support\Str::before(auth()->user()->name, ' ') }}</span>
    </button>
    <ul class="dropdown-menu dropdown-menu-end">
        <li><a class="dropdown-item" href="{{ route(auth()->user()->role.'.profile.edit') }}" @if(request()->routeIs('*.profile.edit')) aria-current="page" @endif>My Profile</a></li>
        <li><hr class="dropdown-divider"></li>
        <li><form method="POST" action="{{ route('logout') }}">@csrf<button class="dropdown-item" type="submit">Log out</button></form></li>
    </ul>
</div>
