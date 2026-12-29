<a class="btn btn-sm btn-default" href="{{ admin_url('report_designer') }}?table={{ (int)$table->id }}&amp;view={{ (int)($reportView ?? 0) }}&amp;ids={{ (int)($record ?? 0) ?: '' }}"
   @if(!isset($record)) onclick="const u=new URL(this.href);u.searchParams.set('ids',Array.from(document.querySelectorAll('.grid-row-checkbox:checked')).map(e=>e.dataset.id).join(','));this.href=u.href" @endif>
    <i class="fa fa-file-pdf-o" aria-hidden="true"></i> {{ trans('exment::report.title') }}
</a>
