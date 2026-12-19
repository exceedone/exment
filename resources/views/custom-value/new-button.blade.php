{{-- grid_tool: inside the data-grid toolbar the button joins the normal flow
     (.exm-grid-tool spacing, DOM order = display order); everywhere else it
     keeps the classic right float.
     The word is shown at every width: on a phone the button was a "+" without a
     word among the other icon buttons of the toolbar, and was not found. --}}
<div class="btn-group {{ !empty($grid_tool) ? 'exm-grid-tool' : 'float-end' }}"@if(empty($grid_tool)) style="margin-right: 5px"@endif>
    <a href="{{admin_url('data/'.$table_name.'/create'). ( isset($params) ? '?' . http_build_query($params) : '' ) }}" class="btn btn-sm btn-success d-flex align-items-center" title="{{trans('admin.new')}}">
        <i class="fa fa-plus p-1" aria-hidden="true"></i><span class="text-nowrap">&nbsp;&nbsp;{{trans('admin.new')}}</span>
    </a>
</div>