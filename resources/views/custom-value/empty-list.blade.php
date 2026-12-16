{{-- A data list with no row: what to do next (Grid\EmptyListHint). --}}
<div class="exm-empty-list text-center text-muted" role="status" style="padding: 24px 12px 32px;">
    <div><i class="fa fa-inbox fa-3x" aria-hidden="true"></i></div>
    <p class="exm-empty-list-message" style="margin: 12px 0;">{{ $message }}@if(!empty($guide))<br>{{ $guide }}@endif</p>
    @if(!empty($clear_url))
        <a href="{{ $clear_url }}" class="btn btn-sm btn-default exm-empty-list-clear">
            <i class="fa fa-times" aria-hidden="true"></i>&nbsp;{{ exmtrans('custom_value.empty_list.clear_filter') }}
        </a>
    @endif
    @if(!empty($create_url))
        <a href="{{ $create_url }}" class="btn btn-sm btn-success exm-empty-list-create">
            <i class="fa fa-plus" aria-hidden="true"></i>&nbsp;{{ trans('admin.new') }}
        </a>
    @endif
</div>
