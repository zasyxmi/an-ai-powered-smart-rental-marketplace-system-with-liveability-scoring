@if(!auth()->check() || (auth()->user()->role === 'tenant' && auth()->user()->account_status === 'active'))
<section class="property-panel mt-4" data-ask-ai data-reset-url="{{ route('properties.ask-ai.reset', $property) }}" data-url="{{ route('properties.ask-ai', $property) }}">
 <div class="d-flex justify-content-between gap-2"><h2 class="h4">✦ Ask AI</h2><button type="button" class="btn btn-sm btn-outline-secondary" data-clear>New Chat</button></div>
 <p class="fw-semibold">AI-Powered Property Assistant</p><p>Ask about this property’s rent, slots, rules or nearby facilities. Bahasa Melayu and English welcome.</p>
 <p class="small text-secondary">Asking about {{ $property->title }}.</p>
 <div class="d-flex flex-wrap gap-2 mb-3">@foreach(['How much is the rent for two occupants?', 'How many slots are available?', 'Are there clinics nearby?', 'Is public transportation available nearby?', 'Are pets allowed?', 'Is this property suitable for students?'] as $suggestion)<button type="button" class="btn btn-sm btn-outline-primary" data-suggestion>{{ $suggestion }}</button>@endforeach</div>
 <div data-messages role="log" aria-label="Ask AI messages" aria-live="polite" class="border rounded p-3 mb-3" style="max-height:32rem;overflow:auto;overflow-wrap:anywhere"></div>
 <p data-loading role="status" hidden>Processing your question…</p><p data-error role="alert" class="text-danger" hidden></p>
 <form data-form><label class="form-label" for="ask-ai-question">Your question</label><textarea id="ask-ai-question" data-question class="form-control" maxlength="{{ config('ask-ai.max_question_characters') }}" rows="3" required></textarea><p class="small text-secondary">Enter to send; Shift+Enter for a new line.</p><button data-send class="btn btn-primary" type="submit">Send</button></form>
 <p class="small text-secondary mt-3 mb-0">AI answers may contain inaccuracies. Verify important rental details before applying; safety and suitability are not guaranteed.</p>
</section>
@push('scripts')<script type="module" src="{{ asset('js/ask-ai.js') }}?v={{ filemtime(public_path('js/ask-ai.js')) }}"></script>@endpush
@endif

