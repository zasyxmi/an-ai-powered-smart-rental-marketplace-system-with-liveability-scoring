@props(['label', 'value', 'href', 'icon'])
<a href="{{ $href }}" class="portal-metric">
    <span class="portal-icon"><x-admin.icon :name="$icon"/></span>
    <span class="portal-metric-text">
        <span class="portal-metric-label">{{ $label }}</span>
        <strong class="portal-metric-value">{{ $value }}</strong>
    </span>
    <span class="portal-metric-arrow" aria-hidden="true">→</span>
</a>
