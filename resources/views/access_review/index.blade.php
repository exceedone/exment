{{-- The periodic reviews of the users and their permissions (ISS00151, stage 2). --}}
@if($admin)
<div class="box box-default" id="access-review-start">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('access_review.start_title') }}</h3></div>
    <form method="post" action="{{ admin_url('access_reviews/start') }}" class="form-horizontal" data-exment-confirm="{{ exmtrans('access_review.start_confirm') }}">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <div class="box-body">
            <p class="help-block">{{ exmtrans('access_review.start_help') }}</p>
            <div class="form-group row"><label class="col-sm-3 control-label">{{ exmtrans('access_review.name') }}</label>
                <div class="col-sm-6"><input type="text" class="form-control" name="name" required maxlength="256" placeholder="{{ exmtrans('access_review.name_placeholder') }}"></div></div>
            <div class="form-group row"><label class="col-sm-3 control-label">{{ exmtrans('access_review.due_on') }}</label>
                <div class="col-sm-3"><input type="date" class="form-control" name="due_on" min="{{ \Carbon\Carbon::today()->toDateString() }}"></div></div>
            @if($organizations->isNotEmpty())
            <div class="form-group row"><label class="col-sm-3 control-label">{{ exmtrans('access_review.reviewers') }}</label>
                <div class="col-sm-8">
                    <p class="help-block">{{ exmtrans('access_review.reviewers_help') }}</p>
                    <table class="table table-condensed">
                        @foreach($organizations as $org)
                        <tr><td style="width:40%">{{ $org->getValue('organization_name') }}</td>
                            <td><input type="text" class="form-control input-sm" name="reviewers[{{ $org->id }}]" maxlength="256" placeholder="{{ exmtrans('access_review.reviewer_placeholder') }}"></td></tr>
                        @endforeach
                    </table>
                </div></div>
            @endif
        </div>
        <div class="box-footer"><button type="submit" class="btn btn-primary pull-right">{{ exmtrans('access_review.start') }}</button></div>
    </form>
</div>
@endif

<div class="box box-default" id="access-review-list">
    <div class="box-header with-border"><h3 class="box-title">{{ exmtrans('access_review.list') }}</h3></div>
    <div class="box-body table-responsive">
        <table class="table table-condensed">
            <thead><tr><th>{{ exmtrans('access_review.name') }}</th><th>{{ exmtrans('access_review.state') }}</th><th>{{ exmtrans('access_review.due_on') }}</th><th>{{ exmtrans('access_review.progress') }}</th><th>{{ exmtrans('access_review.started_at') }}</th></tr></thead>
            <tbody>
            @foreach($reviews as $review)
                @php($p = $progress[$review->id])
                <tr data-access-review="{{ $review->id }}">
                    <td><a href="{{ admin_urls('access_reviews', $review->id) }}">{{ $review->name }}</a></td>
                    <td>{{ exmtrans('access_review.states.' . $review->status) }}</td>
                    <td>{{ optional($review->due_on)->format('Y-m-d') }}</td>
                    <td>{{ exmtrans('access_review.progress_text', ['decided' => $p['decided'], 'total' => $p['total']]) }}</td>
                    <td>{{ optional($review->created_at)->format('Y-m-d') }}</td>
                </tr>
            @endforeach
            @if($reviews->isEmpty())
                <tr><td colspan="5">{{ exmtrans('access_review.none') }}</td></tr>
            @endif
            </tbody>
        </table>
    </div>
</div>
