<nav aria-label="Payment management" class="d-flex flex-wrap gap-2 mb-4">
    @foreach (['index'=>'Overview','transactions.index'=>'Transactions','bills.index'=>'Rental Bills','reminders.index'=>'Reminders'] as $destination=>$label)
        <?php $active = request()->routeIs('admin.payments.'.$destination) || ($destination !== 'index' && request()->routeIs('admin.payments.'.str_replace('.index','.*',$destination))); ?>
        <a class="btn btn-sm {{ $active ? 'btn-primary' : 'btn-outline-secondary' }}" href="{{ route('admin.payments.'.$destination) }}" @if($active) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
