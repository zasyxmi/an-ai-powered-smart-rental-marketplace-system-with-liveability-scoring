@props(['name' => 'dashboard'])
<svg {{ $attributes->class(['admin-icon']) }} width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
@if($name === 'menu')<path d="M4 6h16M4 12h16M4 18h16"/>
@elseif($name === 'logout')<path d="M9 4H4v16h5M10 12h10m-4-4 4 4-4 4"/>
@elseif($name === 'home')<path d="m3 10 9-7 9 7M5 9v12h14V9M9 21v-8h6v8"/>
@elseif($name === 'users')<circle cx="9" cy="8" r="3"/><path d="M3 21v-2a6 6 0 0 1 12 0v2M16 5a3 3 0 0 1 0 6M18 15a5 5 0 0 1 3 4v2"/>
@elseif($name === 'key')<circle cx="8" cy="8" r="5"/><path d="m12 12 9 9M16 16l3-3M18 18l3-3"/>
@elseif($name === 'document')<path d="M14 3H5v18h14V8zM14 3v5h5M8 12h8M8 16h6"/>
@else<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>
@endif
</svg>
