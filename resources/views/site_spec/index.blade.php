{{-- The design document of the site (SiteSpec): what, and in which form --}}
<div class="box box-default" id="site-spec">
    <div class="box-body">
        <p>{{ exmtrans('site_spec.help') }}</p>
        <form method="POST" action="{{ $action }}" id="site-spec-form">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <div class="form-group">
                <label>{{ exmtrans('site_spec.scope') }}</label>
                <div class="radio"><label><input type="radio" name="scope" value="all" checked> {{ exmtrans('site_spec.scope_all') }}</label></div>
                <div class="radio"><label><input type="radio" name="scope" value="tables"> {{ exmtrans('site_spec.scope_tables') }}</label></div>
                <select name="tables[]" multiple class="form-control" size="8" style="max-width:480px" aria-label="{{ exmtrans('site_spec.scope_tables') }}">
                    @foreach($tables as $table)
                        <option value="{{ $table['name'] }}">{{ $table['label'] }} ({{ $table['name'] }})</option>
                    @endforeach
                </select>
            </div>
            <div class="form-group">
                <label>{{ exmtrans('site_spec.sections_label') }}</label>
                <div>
                    @foreach($sections as $section)
                        <label class="checkbox-inline"><input type="checkbox" name="sections[]" value="{{ $section }}" checked> {{ exmtrans('site_spec.sections.' . $section) }}</label>
                    @endforeach
                </div>
            </div>
            <div class="form-group">
                <label>{{ exmtrans('site_spec.format') }}</label>
                <div class="radio"><label><input type="radio" name="format" value="xlsx" checked> {{ exmtrans('site_spec.format_xlsx') }}</label></div>
                <div class="radio"><label><input type="radio" name="format" value="md"> {{ exmtrans('site_spec.format_md') }}</label></div>
                <div class="radio"><label><input type="radio" name="format" value="pdf"> {{ exmtrans('site_spec.format_pdf') }}</label></div>
            </div>
            <p class="help-block">{{ exmtrans('site_spec.secret_note') }}</p>
            <button type="submit" class="btn btn-primary" id="site-spec-download"><i class="fa fa-download"></i> {{ exmtrans('site_spec.download') }}</button>
        </form>
    </div>
</div>
