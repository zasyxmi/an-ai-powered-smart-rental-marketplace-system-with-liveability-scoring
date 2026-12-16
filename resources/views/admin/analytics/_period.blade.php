<section class="admin-card mb-4">
    <form method="GET" action="{{ $action }}" class="row g-3 align-items-end">
        <div class="col-sm-4">
            <label for="period" class="form-label">Period (Malaysia)</label>
            <select name="period" id="period" class="form-select">
                @foreach (\App\Services\AnalyticsPeriod::PRESETS as $key=>$label)
                    <option value="{{ $key }}" @selected($period->preset === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        @foreach (['from'=>'Custom start','to'=>'Custom end'] as $field=>$label)
            <div class="col-6 col-sm-3"><label for="{{ $field }}" class="form-label">{{ $label }}</label><input class="form-control" type="date" name="{{ $field }}" id="{{ $field }}" value="{{ $period->filters()[$field] ?? '' }}"></div>
        @endforeach
        <div class="col-sm-2"><button class="btn btn-primary" type="submit">Apply</button></div>
    </form>
    <p class="small text-secondary mb-0 mt-3">{{ $period->label() }} · Current snapshots at {{ $period->now->format('d M Y, H:i') }} MYT</p>
</section>
