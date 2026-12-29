<a class="btn btn-sm btn-default" href="{{ admin_url('report_designer') }}?table={{ (int)$table->id }}&amp;view={{ (int)($reportView ?? 0) }}&amp;ids={{ (int)($record ?? 0) ?: '' }}"
   @if(!isset($record)) data-pjax="0" onclick="
       const ids = Array.from(document.querySelectorAll('.grid-row-checkbox:checked')).map(e => e.dataset.id);
       const url = new window.URL(ids.length ? this.href : window.location.href);
       if (ids.length) url.searchParams.set('ids', ids.join(','));
       else url.searchParams.set('_report_selection', '1');
       event.preventDefault(); event.stopPropagation(); window.location.assign(url.href);
   " @endif>
    <i class="fa fa-file-pdf-o" aria-hidden="true"></i> {{ trans('exment::report.title') }}
</a>
