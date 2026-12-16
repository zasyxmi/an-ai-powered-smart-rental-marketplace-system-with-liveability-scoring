<span class="badge {{ in_array($outcome, ['success', 'callback_acknowledged'], true) ? 'text-bg-success' : 'text-bg-light border text-danger' }}">
    {{ ucfirst(str_replace('_', ' ', $outcome)) }}
</span>
