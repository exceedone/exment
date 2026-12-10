<input type="hidden" id="confirm_required_title" value="{{trans('admin.confirm')}}">
<input type="hidden" id="confirm_required_text" value="{{exmtrans('custom_form.message.confirm_required')}}">
<input type="hidden" id="formroot" value="{{ $formroot }}">
<input type="hidden" id="resize_box_tooltip" value="{{ exmtrans('custom_form.resize_box_tooltip') }}">
<input type="hidden" id="delete_title" value="{{ exmtrans('common.deleted') }}">
<input type="hidden" id="delete_revert_message" value="{{ exmtrans('custom_form.message.delete_revert_message') }}">
<input type="hidden" id="validate_error_message" value="{{ exmtrans('custom_form.message.validate_error_message') }}">
<input type="hidden" id="validate_error_title" value="{{ exmtrans('common.error') }}">
<input type="hidden" id="validate_image_error_message" value="{{ str_replace(':attribute', exmtrans('custom_form.image'), trans('validation.image')) }}">

<form id="custom_form_form" method="POST" action="{{$endpoint}}" accept-charset="UTF-8" pjax-container class="custom_form_form">
    {{-- Form basic setting --}}
    <div class="form-horizontal">
        {!! $headerBox !!}
    </div>
    
    @foreach($custom_form_blocks as $index => $custom_form_block)
<div class="box box-custom_form_block">
    <div class="box-header card-header with-border d-flex p-2 px-3">
        <h3 class="box-title">{{$custom_form_block['label']}}</h3>
        <div class="box-tools ms-auto">
            <button type="button" class="btn btn-box-tool shadow-none" 
                    data-bs-toggle="collapse" 
                    data-bs-target="#custom_form_block_{{$index}}">
                <i class="fa fa-minus"></i>
            </button>
        </div>
    </div>
    <!-- /.box-header -->

        <div class="box-body show" id="custom_form_block_{{$index}}">
            {{-- Use checkbox only relation block --}} 
            @if($custom_form_block['form_block_type'] != '0')
            <div class="custom_form_block_available pt-3 ms-3" style="padding-left:0px;">
                <input type="checkbox" name="{{ $custom_form_block['header_name'] }}[available]" value="1" id="custom_form_block_{{ $custom_form_block['header_name'] }}__available_" class="icheck icheck_toggleblock custom_form_block_available" data-add-icheck="1" {{ $custom_form_block['available'] ? 'checked' : '' }} />
                <label for="custom_form_block_{{ $custom_form_block['header_name'] }}__available_">{{ exmtrans('common.available') }}</label>
            </div>
            @else 
            <input type="hidden" name="{{ $custom_form_block['header_name'] }}[available]" value="{{ $custom_form_block['available'] }}" class="custom_form_block_available" />
            @endif

        <div class="custom_form_block row collapse {{ $custom_form_block['available'] ? 'show' : '' }} p-3">
            {{-- Form Block Label --}}
            <div class="col-12">
                {{-- select hasmany or hasmanytable --}}
                @if($custom_form_block['form_block_type'] == '1')
                @php
                    $hasManyTypeId = "custom_form_block_{$custom_form_block['id']}__options__hasmany_type_";
                    $lazyLoadId = "custom_form_block_{$custom_form_block['id']}__options__lazy_load_enabled_";
                    $lazyLoadName = "{$custom_form_block['header_name']}[options][lazy_load_enabled]";
                    $lazyLoadErrorKey = str_replace(['[', ']'], ['.', ''], $lazyLoadName);
                    $hasManyType = boolval(\Illuminate\Support\Arr::get($custom_form_block, 'hasmany_type'));
                    $lazyLoadEnabled = $hasManyType && boolval(\Illuminate\Support\Arr::get($custom_form_block, 'lazy_load_enabled'));
                @endphp
                <div class="form-group mb-3">
                    <input type="checkbox" name="{{ $custom_form_block['header_name'] }}[options][hasmany_type]" value="1" id="{{ $hasManyTypeId }}" class="icheck icheck_hasmany_type" data-add-icheck="1" {{ $hasManyType ? 'checked' : '' }} />
                    <label for="{{ $hasManyTypeId }}">{{ exmtrans('custom_form.hasmany_type') }}</label>
                    <i class="fa fa-info-circle" 
                       data-help-text="{{exmtrans('custom_form.help.hasmany_type_table')}}" 
                       data-help-title="{{exmtrans('custom_form.hasmany_type')}}"></i>
                </div>
                <div class="form-group mb-3 {{ $errors->has($lazyLoadErrorKey) ? 'has-error' : '' }}">
                    <input type="hidden" name="{{ $lazyLoadName }}" value="0" />
                    <input type="checkbox" name="{{ $lazyLoadName }}" value="1" id="{{ $lazyLoadId }}" class="icheck icheck_lazy_load_enabled" data-add-icheck="1" {{ $lazyLoadEnabled ? 'checked' : '' }} {{ $hasManyType ? '' : 'disabled' }} />
                    <label for="{{ $lazyLoadId }}">{{ exmtrans('custom_form.lazy_load_enabled') }}</label>
                    <i class="fa fa-info-circle" 
                       data-help-text="{{exmtrans('custom_form.help.lazy_load_enabled')}}" 
                       data-help-title="{{exmtrans('custom_form.lazy_load_enabled')}}"></i>
                    @error($lazyLoadErrorKey)
                    <span class="help-block text-danger">{{ $message }}</span>
                    @enderror
                </div>
                {{-- the number column the rows are kept in order by (#1595) --}}
                @php
                    $sortColumnId = "custom_form_block_{$custom_form_block['id']}__options__sort_column_";
                    $sortColumn = strval(\Illuminate\Support\Arr::get($custom_form_block, 'sort_column'));
                @endphp
                <div class="form-group mb-3 d-flex align-items-center">
                    <label for="{{ $sortColumnId }}" class="control-label" style="padding-right:15px;">{{ exmtrans('custom_form.sort_column') }}</label>
                    <select name="{{ $custom_form_block['header_name'] }}[options][sort_column]" id="{{ $sortColumnId }}" class="form-control input-sm" style="width:260px;">
                        <option value=""></option>
                        @foreach (\Illuminate\Support\Arr::get($custom_form_block, 'sort_columns', []) as $sortName => $sortLabel)
                        <option value="{{ $sortName }}" {{ $sortColumn === strval($sortName) ? 'selected' : '' }}>{{ $sortLabel }}</option>
                        @endforeach
                    </select>
                    <i class="fa fa-info-circle ms-2"
                       data-help-text="{{exmtrans('custom_form.help.sort_column')}}"
                       data-help-title="{{exmtrans('custom_form.sort_column')}}"></i>
                </div>
                @endif
            </div>
            <div class="form-inline col-12 pt-3">
                {{-- wraps: the names in the other languages go on the next line, not out of the box --}}
                <div class="d-flex flex-wrap align-items-center gap-3">
                    <div class="form-group d-flex align-items-center">
                        <label class="control-label" style="padding-right:15px;">{{ exmtrans('custom_form.form_block_name') }}</label>
                        <input type="text" name="{{ $custom_form_block['header_name'] }}[form_block_view_name]" value="{{ $custom_form_block['form_block_view_name'] }}" class="form-control" style="width:400px;max-width:100%;" />
                    </div>
                    {{-- the name in the other languages (ISS02859) --}}
                    @foreach (\Exceedone\Exment\Services\NameLocales::locales() as $nameLocale)
                    <div class="form-group d-flex align-items-center">
                        <input type="text" name="{{ $custom_form_block['header_name'] }}[name_locales][{{ $nameLocale }}]" value="{{ array_get($custom_form_block, 'name_locales.' . $nameLocale) }}" class="form-control input-sm" style="width:160px;" maxlength="256"
                            placeholder="{{ \Exceedone\Exment\Services\NameLocales::localeName($nameLocale) }}" title="{{ exmtrans('name_locales.name_in', \Exceedone\Exment\Services\NameLocales::localeName($nameLocale)) }}" />
                    </div>
                    @endforeach
                    {{-- select hasmany or hasmanytable --}}
                    @if($custom_form_block['form_block_type'] != '0')
                    <div class="form-group d-flex align-items-center">
                        <label class="control-label" style="padding-left:15px;padding-right:15px;">{{ exmtrans('custom_form.form_block_order') }}</label>
                        <input type="number" name="{{ $custom_form_block['header_name'] }}[options][form_block_order]" value="{{ $custom_form_block['form_block_order'] }}" class="form-control" style="width:70px" min="0" step="1" />
                    </div>
                    @endif
                    </div>
                </div>

                @if($custom_form_block['form_block_type'] != '2')
                <div class="col-12" style="margin-top:2em;">
                    <h4>{{ exmtrans('custom_form.items') }}</h4>
                    <span class="help-block">
                        <i class="fa fa-info-circle"></i>&nbsp;{!! exmtrans('custom_form.help.items') !!}
                    </span>
                </div>


                <div class="row">
                <div class="col-9">
                    <div class="custom_form_column_block pt-3"
                        data-form_block_type="{{$custom_form_block['form_block_type']}}" data-form_block_target_table_id="{{$custom_form_block['form_block_target_table_id']}}">

                        <div class="custom_form_column_items">
                            @foreach($custom_form_block['custom_form_rows'] as $custom_form_item_row)
                                @include('exment::custom-form.row-columns.row', ['row' => $custom_form_item_row])
                            @endforeach

                            <div class="row pt-3 row-eq-height row_{{$custom_form_block['form_block_type']}}_{{$custom_form_block['form_block_target_table_id']}}">
                                @include('exment::custom-form.row-columns.addarea')
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-3 custom_form_column_block"
                    data-form_block_type="{{$custom_form_block['form_block_type']}}" data-form_block_target_table_id="{{$custom_form_block['form_block_target_table_id']}}">
                    <h5 class="bold">{{ exmtrans('custom_form.items') }} {{ exmtrans('custom_form.suggest_items') }}</h5>
                    @foreach($custom_form_block['suggests'] as $suggest)
                    <div class="custom_form_column_block_inner">
                        <h5>{{$suggest['label']}}
                            @if($suggest['form_column_type'] == '0')
                                <button type="button" class="btn-addallitems btn btn-xs btn-default"><i class="fa fa-arrow-left"></i>&nbsp;{{ exmtrans('custom_form.add_all_items') }}</button>
                            @endif
                        </h5>
                        <div class="custom_form_column_suggests"
                            data-draggable_clone="{{$suggest['clone']}}" data-form_column_type="{{$suggest['form_column_type']}}">
                                <div class="draggables" data-connecttosortable="row_{{$custom_form_block['form_block_type']}}_{{$custom_form_block['form_block_target_table_id']}}">
                                    @foreach($suggest['custom_form_columns'] as $custom_form_column)
                                        @include("exment::custom-form.form-item", ['custom_form_column' => $custom_form_column, 'suggest' => true])
                                    @endforeach
                                </div>
                        </div>
                    </div>
                    @endforeach 
                    
                    {{-- for template --}}
                    <div class="template_item_block">
                    @foreach($custom_form_block['suggests'] as $suggest) 
                        @if($suggest['form_column_type'] == '99')
                            @continue
                        @endif
                        @foreach($suggest['custom_form_columns'] as $custom_form_column)
                        <div style="display:none;" data-form_column_target_id="{{$custom_form_column['form_column_target_id']}}" data-form_column_type="{{$custom_form_column['form_column_type']}}">
                            @include("exment::custom-form.form-item", ['custom_form_column' => $custom_form_column, 'suggest' => true, 'template_item' => true])
                        </div>
                        @endforeach 
                    @endforeach
                    </div>

                    <div class="template_item_column d-none">
                        @include('exment::custom-form.row-columns.column')
                    </div>

                    <div class="template_item_row d-none">
                        <div class="row pt-3 row-eq-height row_{{$custom_form_block['form_block_type']}}_{{$custom_form_block['form_block_target_table_id']}}">
                            @include('exment::custom-form.row-columns.addarea')
                        </div>
                    </div>
                </div>
                </div>

                @endif {{-- / custom_form_block_form_block_type != '2' --}}

            </div>
        </div>
        <!-- /.box-body -->

        {{-- set form --}} 
        @include('exment::custom-form.fields.block-hidden', ['param_name' => 'form_block_type'])
        @include('exment::custom-form.fields.block-hidden', ['param_name' => 'form_block_target_table_id'])
        @include('exment::custom-form.fields.block-hidden-disabled', ['param_name' => 'header_name'])
    </div>

    @endforeach
    {{-- /custom_form_block --}}
{{ csrf_field() }} @if($editmode)
    <input type="hidden" name="_method" value="PUT" class="_method" /> @endif

    
    <div style="background-color: #FFF; width: 100%; overflow: hidden; padding: 10px; margin-bottom:2em;">
        <div class="btn-group float-end flex-row-reverse">
            <button type="submit" id="admin-submit" class="btn btn-primary pull-right" data-loading-text="<i class='fa fa-spinner fa-spin '></i> {{__('admin.save')}}">@lang('admin.save')</button>
        
            <label class="pull-right" style="margin: 5px 10px 0 0;">
                <input type="checkbox" class="after-submit" name="after-save" value="1" {{ $after_save == 1 ? 'checked' : '' }}> @lang('admin.continue_editing')
            </label>
        </div>
    </div>

</form>