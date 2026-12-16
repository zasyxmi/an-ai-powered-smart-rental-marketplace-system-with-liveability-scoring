@props(['user', 'size' => 40])
@php($photoUrl = $user?->profilePhotoUrl())
<span {{ $attributes->class(['profile-avatar']) }} style="--avatar-size:{{ (int)$size }}px">
    @if($photoUrl)<img src="{{ $photoUrl }}" alt="{{ $user->name }}'s profile photo" width="{{ (int)$size }}" height="{{ (int)$size }}" loading="lazy">
    @else<span aria-hidden="true">{{ mb_strtoupper(mb_substr($user?->name ?? '?', 0, 1)) }}</span><span class="visually-hidden">{{ $user?->name ?? 'Participant' }}</span>@endif
</span>
