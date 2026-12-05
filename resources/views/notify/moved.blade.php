{{-- The old notify page: where the settings went (NotifyController::index). Text only, the links as links. --}}
<div class="callout callout-warning" id="notify-moved">
    <h4><i class="fa fa-warning" aria-hidden="true"></i> {{ exmtrans('notify.notify_moved') }}</h4>
    <p>{{ exmtrans('notify.message.notify_moved') }}</p>
    <ul class="list-unstyled mb-0">
        <li><a href="{{ $manual_url }}" target="_blank" rel="noopener">{{ exmtrans('notify.notify_moved_manual') }} <i class="fa fa-external-link" aria-hidden="true"></i></a></li>
        <li><a href="{{ $table_url }}">{{ exmtrans('custom_table.header') }}</a></li>
    </ul>
</div>
