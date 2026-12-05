{{-- The design document of the site (ISS02953): choose the tables and the parts, download Markdown. Data from DesignDocumentController::index. --}}
<div class="box card">
    <form method="POST" action="{{ $action }}" class="form-horizontal">
        @csrf
        <div class="box-body">
            <p>{{ exmtrans('design_document.description') }}</p>
            <p class="help-block">{{ exmtrans('design_document.secrets_note') }}</p>
            @if ($errors->any())
                <div class="alert alert-danger">{{ $errors->first() }}</div>
            @endif
            <div class="form-group">
                <label class="col-sm-2 control-label">{{ exmtrans('design_document.cover_scope') }}</label>
                <div class="col-sm-8">
                    <label style="font-weight:normal;display:block"><input type="radio" name="scope" value="all" checked> {{ exmtrans('design_document.scope_all') }}</label>
                    <label style="font-weight:normal;display:block"><input type="radio" name="scope" value="tables"> {{ exmtrans('design_document.scope_tables') }}</label>
                    <select name="tables[]" multiple size="8" class="form-control" aria-label="{{ exmtrans('design_document.scope_tables') }}">
                        @foreach ($tables as $table)
                            <option value="{{ $table->table_name }}">{{ $table->table_view_name }} ({{ $table->table_name }})</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="form-group">
                <label class="col-sm-2 control-label">{{ exmtrans('design_document.format') }}</label>
                <div class="col-sm-8">
                    <label style="font-weight:normal;display:inline-block;margin-right:12px"><input type="radio" name="format" value="md" checked> {{ exmtrans('design_document.format_md') }}</label>
                    <label style="font-weight:normal;display:inline-block;margin-right:12px"><input type="radio" name="format" value="xlsx"> {{ exmtrans('design_document.format_xlsx') }}</label>
                </div>
            </div>
            <div class="form-group">
                <label class="col-sm-2 control-label">{{ exmtrans('design_document.parts') }}</label>
                <div class="col-sm-8">
                    @foreach ($sections as $section)
                        <label style="font-weight:normal;display:inline-block;margin-right:12px"><input type="checkbox" name="sections[]" value="{{ $section }}" checked @if ($section === 'tables') onclick="return false" @endif> {{ exmtrans('design_document.sections.' . $section) }}</label>
                    @endforeach
                </div>
            </div>
        </div>
        <div class="box-footer">
            <div class="col-sm-offset-2 col-sm-8">
                <button type="submit" class="btn btn-primary"><i class="fa fa-download" aria-hidden="true"></i> {{ exmtrans('design_document.download_button') }}</button>
            </div>
        </div>
    </form>
</div>

{{-- what changed since a design document kept (ISS02953, PR 3) --}}
<div class="box card">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('design_document.compare_header') }}</h3></div>
    <form method="POST" action="{{ $compareAction }}" class="form-horizontal">
        @csrf
        <div class="box-body">
            <p class="help-block">{{ exmtrans('design_document.compare_help', ['count' => \Exceedone\Exment\Services\DesignDocumentHistory::KEEP_COUNT, 'days' => \Exceedone\Exment\Services\DesignDocumentHistory::KEEP_DAYS]) }}</p>
            @if (empty($kept))
                <p>{{ exmtrans('design_document.kept_none') }}</p>
            @else
                <div class="form-group">
                    <label class="col-sm-2 control-label" for="dd-before">{{ exmtrans('design_document.compare_before') }}</label>
                    <div class="col-sm-8">
                        <select id="dd-before" name="before" class="form-control">
                            @foreach ($kept as $item)
                                <option value="{{ $item['name'] }}">{{ $item['at'] }} {{ $item['by'] }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div class="form-group">
                    <label class="col-sm-2 control-label" for="dd-after">{{ exmtrans('design_document.compare_after') }}</label>
                    <div class="col-sm-8">
                        <select id="dd-after" name="after" class="form-control">
                            <option value="now">{{ exmtrans('design_document.compare_now') }}</option>
                            @foreach ($kept as $item)
                                <option value="{{ $item['name'] }}">{{ $item['at'] }} {{ $item['by'] }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div class="form-group">
                    <label class="col-sm-2 control-label">{{ exmtrans('design_document.format') }}</label>
                    <div class="col-sm-8">
                        <label style="font-weight:normal;display:inline-block;margin-right:12px"><input type="radio" name="format" value="md" checked> {{ exmtrans('design_document.format_md') }}</label>
                        <label style="font-weight:normal;display:inline-block;margin-right:12px"><input type="radio" name="format" value="xlsx"> {{ exmtrans('design_document.format_xlsx') }}</label>
                    </div>
                </div>
            @endif
        </div>
        @if (!empty($kept))
            <div class="box-footer">
                <div class="col-sm-offset-2 col-sm-8">
                    <button type="submit" class="btn btn-default"><i class="fa fa-exchange" aria-hidden="true"></i> {{ exmtrans('design_document.compare_button') }}</button>
                </div>
            </div>
        @endif
    </form>
</div>
