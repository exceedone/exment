{{-- An automation made or changed: AutomationController@create / edit --}}
@php
    $automationErrors = (array) session('automation_errors', []);
@endphp
@if(count($automationErrors) > 0)
<div class="alert alert-danger automation-errors">
    <ul style="margin-bottom: 0;">
        @foreach($automationErrors as $error)
            <li>{{ $error }}</li>
        @endforeach
    </ul>
</div>
@endif
<div class="row">
    <div class="col-md-7">
        @include('exment::automation.builder')
        <div class="box box-default" id="automation-form">
            <div class="box-header with-border">
                <h3 class="box-title">{{ isset($flow) ? exmtrans('automation.screen.edit') : exmtrans('automation.screen.create') }}</h3>
                <div class="box-tools">
                    <a href="{{ admin_url('automations') }}" class="btn btn-sm btn-default"><i class="fa fa-list"></i> {{ trans('admin.list') }}</a>
                </div>
            </div>
            <form method="post" action="{{ admin_url('automations') }}" class="form-horizontal automation-form">
                <div class="box-body">
                    <input type="hidden" name="_token" value="{{ csrf_token() }}">
                    @if(isset($flow))<input type="hidden" name="id" value="{{ $flow->id }}">@endif
                    <div class="form-group">
                        <label class="col-sm-2 control-label" for="automation-name">{{ exmtrans('automation.screen.name') }}</label>
                        <div class="col-sm-10"><input type="text" id="automation-name" name="name" class="form-control" maxlength="200" value="{{ $name }}"></div>
                    </div>
                    <div class="form-group">
                        <label class="col-sm-2 control-label" for="automation-definition">{{ exmtrans('automation.screen.definition') }}</label>
                        <div class="col-sm-10">
                            <textarea id="automation-definition" name="definition" class="form-control" rows="18" spellcheck="false" style="font-family: monospace;">{{ $definition }}</textarea>
                            <p class="help-block">{{ exmtrans('automation.screen.definition_help') }}</p>
                        </div>
                    </div>
                    <p class="text-warning col-sm-offset-2 automation-runs-as-maker"><i class="fa fa-exclamation-triangle"></i> {{ exmtrans('automation.screen.runs_as_maker') }}</p>
                    @if(!isset($flow))
                    <p class="text-muted col-sm-offset-2 automation-new-off">{{ exmtrans('automation.screen.new_is_off') }}</p>
                    @endif
                </div>
                <div class="box-footer">
                    <button type="submit" class="btn btn-primary pull-right automation-save">{{ trans('admin.save') }}</button>
                </div>
            </form>
        </div>
        <script>window.exmAutomationBuilder && window.exmAutomationBuilder();</script>
    </div>
    <div class="col-md-5">
        <div class="box box-default" id="automation-lines">
            <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('automation.screen.as_sentences') }}</h3></div>
            <div class="box-body">
                @if(count($lines) === 0)
                    <p class="text-muted">{{ exmtrans('automation.screen.json_error') }}</p>
                @else
                    <pre class="automation-lines" style="white-space: pre-wrap;">{{ implode("\n", $lines) }}</pre>
                @endif
                <p class="text-muted"><small>{{ exmtrans('automation.screen.as_sentences_help') }}</small></p>
            </div>
        </div>
        @if(isset($flow))
        <div class="box box-default" id="automation-test">
            <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('automation.screen.test') }}</h3></div>
            <form method="post" action="{{ admin_urls('automations', $flow->id, 'test') }}" class="automation-test-form">
                <div class="box-body">
                    <input type="hidden" name="_token" value="{{ csrf_token() }}">
                    <p class="text-muted">{{ exmtrans('automation.screen.test_help') }}</p>
                    <div class="form-group">
                        <label for="automation-record-id">{{ exmtrans('automation.screen.record_id') }}</label>
                        <input type="number" min="1" id="automation-record-id" name="record_id" class="form-control" value="{{ old('record_id') }}">
                    </div>
                </div>
                <div class="box-footer">
                    <a href="{{ admin_urls('automations', $flow->id, 'runs') }}" class="btn btn-default">{{ exmtrans('automation.screen.runs') }}</a>
                    <button type="submit" class="btn btn-info pull-right automation-test-run">{{ exmtrans('automation.screen.test_run') }}</button>
                </div>
            </form>
        </div>
        @endif
        <div class="box box-default collapsed-box" id="automation-reference">
            <div class="box-header with-border">
                <h3 class="box-title">{{ exmtrans('automation.screen.reference') }}</h3>
                <div class="box-tools pull-right"><button type="button" class="btn btn-box-tool" data-widget="collapse"><i class="fa fa-plus"></i></button></div>
            </div>
            <div class="box-body">
                <p><strong>{{ exmtrans('automation.screen.trigger') }}</strong>:
                    @foreach($triggers as $trigger)<code>{{ $trigger }}</code> {{ exmtrans('automation.trigger.' . $trigger) }}@if(!$loop->last) / @endif @endforeach</p>
                <p><strong>{{ exmtrans('automation.screen.actions') }}</strong>:
                    @foreach($actions as $action)<code>{{ $action }}</code> {{ exmtrans('automation.action.' . $action) }}@if(!$loop->last) / @endif @endforeach</p>
                <p><strong>{{ exmtrans('automation.screen.tables') }}</strong>:</p>
                <ul class="automation-tables" style="max-height: 200px; overflow-y: auto;">
                    @foreach($tables as $tableName => $viewName)<li><code>{{ $tableName }}</code> {{ $viewName }}</li>@endforeach
                </ul>
            </div>
        </div>
    </div>
</div>
