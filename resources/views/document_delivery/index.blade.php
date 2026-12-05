<div class="box box-default" id="document-delivery">
    <div class="box-header with-border">
        <h3 class="box-title">{{ exmtrans('document_delivery.header') }}：{{ $value->getLabel() }}</h3>
        <div class="box-tools"><a href="{{ $value->getUrl() }}" class="btn btn-sm btn-default">{{ trans('admin.back') }}</a></div>
    </div>
    <div class="box-body">
        <p class="help-block">{{ exmtrans('document_delivery.help', ['days' => $days]) }}</p>
        @if($issues->isEmpty())
            <p>{{ exmtrans('document_delivery.no_issue') }}</p>
        @endif
        @foreach($issues as $issue)
            <div class="card" style="border:1px solid #ddd;border-radius:4px;padding:12px;margin-bottom:12px;" data-document-issue="{{ $issue->id }}">
                <h4 style="margin-top:0;">{{ $issue->file_name }} <small>{{ optional($issue->created_at)->format('Y-m-d H:i') }}</small></h4>
                @if($mayIssue)
                <form method="post" action="{{ $base . '/' . $issue->id }}" class="form-horizontal">
                    <input type="hidden" name="_token" value="{{ csrf_token() }}">
                    <div class="form-group row"><label class="col-sm-2 control-label">{{ exmtrans('document_delivery.to_email') }}</label>
                        <div class="col-sm-5"><input type="email" class="form-control" name="to_email" required maxlength="256"></div></div>
                    <div class="form-group row"><label class="col-sm-2 control-label">{{ exmtrans('document_delivery.to_name') }}</label>
                        <div class="col-sm-5"><input type="text" class="form-control" name="to_name" maxlength="256" placeholder="{{ exmtrans('document_delivery.to_name_placeholder') }}"></div></div>
                    <div class="form-group row"><label class="col-sm-2 control-label">CC</label>
                        <div class="col-sm-5"><input type="text" class="form-control" name="cc" maxlength="2000" placeholder="{{ exmtrans('document_delivery.cc_placeholder') }}"></div></div>
                    <div class="form-group row"><label class="col-sm-2 control-label">{{ exmtrans('document_delivery.subject') }}</label>
                        <div class="col-sm-7"><input type="text" class="form-control" name="subject" maxlength="512" placeholder="{{ exmtrans('document_delivery.subject_placeholder') }}"></div></div>
                    <div class="form-group row"><label class="col-sm-2 control-label">{{ exmtrans('document_delivery.days') }}</label>
                        <div class="col-sm-2"><input type="number" class="form-control" name="days" min="1" max="365" value="{{ $days }}"></div></div>
                    <div class="form-group row"><div class="col-sm-offset-2 col-sm-8"><button type="submit" class="btn btn-primary">{{ exmtrans('document_delivery.send') }}</button></div></div>
                </form>
                @endif
                @php($sent = $deliveries[$issue->id] ?? collect())
                @if($sent->isNotEmpty())
                <table class="table table-condensed">
                    <thead><tr><th>{{ exmtrans('document_delivery.to_email') }}</th><th>{{ exmtrans('document_delivery.sent_at') }}</th><th>{{ exmtrans('document_delivery.state') }}</th><th>{{ exmtrans('document_delivery.opened') }}</th><th>{{ exmtrans('document_delivery.downloaded') }}</th><th></th></tr></thead>
                    <tbody>
                    @foreach($sent as $delivery)
                        <tr data-document-delivery="{{ $delivery->id }}">
                            <td>{{ $delivery->to_email }}@if(count((array)$delivery->cc) > 0) <small>(CC {{ implode(', ', (array)$delivery->cc) }})</small>@endif</td>
                            <td>{{ optional($delivery->created_at)->format('Y-m-d H:i') }}</td>
                            <td>{{ exmtrans('document_delivery.states.' . $delivery->state()) }}</td>
                            <td>{{ isset($delivery->first_opened_at) ? $delivery->first_opened_at->format('Y-m-d H:i') . ' (' . $delivery->open_count . ')' : '' }}</td>
                            <td>{{ isset($delivery->first_downloaded_at) ? $delivery->first_downloaded_at->format('Y-m-d H:i') . ' (' . $delivery->download_count . ')' : '' }}</td>
                            <td>
                                @if($mayIssue && $delivery->usable())
                                <form method="post" action="{{ $base . '/' . $issue->id . '/' . $delivery->id . '/revoke' }}" style="margin:0" data-exment-confirm="{{ exmtrans('document_delivery.revoke_confirm') }}">
                                    <input type="hidden" name="_token" value="{{ csrf_token() }}">
                                    <button type="submit" class="btn btn-xs btn-default">{{ exmtrans('document_delivery.revoke') }}</button>
                                </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
                @endif
            </div>
        @endforeach
    </div>
</div>
