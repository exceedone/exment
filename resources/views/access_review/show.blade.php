{{-- A review: the people to look at, and what was decided (ISS00151, stage 2). --}}
@php($name = fn ($id) => isset($users[$id]) ? $users[$id]->getValue('user_name') . ' (' . $users[$id]->getValue('user_code') . ')' : (isset($id) ? '#' . $id : exmtrans('access_review.administrators')))
<div class="box box-default" id="access-review-head" data-access-review="{{ $review->id }}">
    <div class="box-header with-border"><h3 class="box-title">{{ $review->name }}</h3>
        <span class="label {{ $review->isOpen() ? 'label-primary' : 'label-default' }}" style="margin-left:8px">{{ exmtrans('access_review.states.' . $review->status) }}</span></div>
    <div class="box-body">
        <p>{{ exmtrans('access_review.progress_text', ['decided' => $progress['decided'], 'total' => $progress['total']]) }}
            ・ {{ exmtrans('access_review.decisions.keep') }} {{ $progress['keep'] }}
            ・ {{ exmtrans('access_review.decisions.remove') }} {{ $progress['remove'] }}
            ・ {{ exmtrans('access_review.decisions.change') }} {{ $progress['change'] }}
            @if(isset($review->due_on)) ・ {{ exmtrans('access_review.due_on') }} {{ $review->due_on->format('Y-m-d') }}@endif</p>
        <p class="help-block">{{ exmtrans($review->isOpen() ? 'access_review.show_help' : 'access_review.closed_help') }}</p>
        @if($admin)
        <a href="{{ admin_urls('access_reviews', $review->id, 'export') }}" class="btn btn-default btn-sm" id="access-review-export" style="margin-bottom:6px"><i class="fa fa-download"></i> {{ exmtrans('access_review.export') }}</a>
        @endif
        @if($admin && $review->isOpen())
        <form method="post" action="{{ admin_urls('access_reviews', $review->id, 'close') }}" style="margin:0" data-exment-confirm="{{ exmtrans('access_review.close_confirm') }}">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <button type="submit" class="btn btn-default btn-sm" id="access-review-close">{{ exmtrans('access_review.close') }}</button>
        </form>
        @endif
    </div>
</div>

<div class="box box-default" id="access-review-items">
    <form method="post" action="{{ admin_urls('access_reviews', $review->id, 'decide') }}">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <div class="box-body table-responsive">
            <table class="table table-condensed">
                <thead><tr>
                    <th>{{ exmtrans('access_review.person') }}</th><th>{{ exmtrans('access_review.role_groups') }}</th><th>{{ exmtrans('access_review.organizations') }}</th>
                    <th>{{ exmtrans('access_review.last_sign_in') }}</th><th>{{ exmtrans('access_review.api_keys') }}</th>@if($admin)<th>{{ exmtrans('access_review.reviewer') }}</th>@endif
                    <th>{{ exmtrans('access_review.decision') }}</th><th>{{ exmtrans('access_review.comment') }}</th>
                </tr></thead>
                <tbody>
                @foreach($items as $item)
                    @php($s = (array) $item->snapshot)
                    <tr data-access-review-item="{{ $item->id }}" data-decision="{{ $item->decision }}">
                        <td>{{ $name($item->base_user_id) }}@if(!empty($s['administrator'])) <span class="label label-warning">{{ exmtrans('access_review.administrator') }}</span>@endif
                            @if(!empty($s['wide'])) <span class="label label-danger" data-access-review-wide="{{ $item->id }}" title="{{ exmtrans('access_review.wide_title') }}: {{ implode('、', array_map(fn ($p) => \Exceedone\Exment\Services\AccessReviews::widePermissionLabel(strval($p)), (array) $s['wide'])) }}">{{ exmtrans('access_review.wide') }}</span>@endif
                            @if(in_array(intval($item->base_user_id), $stopped, true)) <span class="label label-default">{{ exmtrans('account_inactivity.states.suspended') }}</span>@endif</td>
                        <td>{{ implode('、', (array)($s['role_groups'] ?? [])) ?: '-' }}</td>
                        <td>{{ implode('、', (array)($s['organizations'] ?? [])) ?: '-' }}</td>
                        <td>{{ isset($s['last_sign_in']) ? substr(strval($s['last_sign_in']), 0, 10) : exmtrans('access_review.never') }}</td>
                        <td>{{ intval($s['api_keys'] ?? 0) }}@if(intval($s['unused_api_keys'] ?? 0) > 0) <span class="text-warning small" data-access-review-unused-keys="{{ $item->id }}">{{ exmtrans('access_review.unused_api_keys', ['count' => intval($s['unused_api_keys']), 'days' => \Exceedone\Exment\Services\AccessReviews::UNUSED_KEY_DAYS]) }}</span>@endif</td>
                        @if($admin)<td>{{ $name($item->reviewer_user_id) }}</td>@endif
                        <td style="white-space:nowrap">
                            @if($review->isOpen() && \Exceedone\Exment\Services\AccessReviews::isOwn($item, $me))
                                <span class="text-muted" data-access-review-own="{{ $item->id }}">{{ exmtrans('access_review.not_own_short') }}</span>
                            @elseif($review->isOpen())
                                @foreach(\Exceedone\Exment\Model\AccessReviewItem::DECISIONS as $decision)
                                <label class="radio-inline"><input type="radio" name="decision[{{ $item->id }}]" value="{{ $decision }}" @if($item->decision === $decision) checked @endif> {{ exmtrans('access_review.decisions.' . $decision) }}</label>
                                @endforeach
                            @else
                                {{ isset($item->decision) ? exmtrans('access_review.decisions.' . $item->decision) : exmtrans('access_review.undecided') }}
                            @endif
                            @if($admin && $item->decision === 'remove' && !in_array(intval($item->base_user_id), $stopped, true))
                                @if($canStop)
                                <button type="submit" class="btn btn-xs btn-warning" formaction="{{ admin_urls('access_reviews', $review->id, 'items', $item->id, 'suspend') }}" data-exment-confirm="{{ exmtrans('account_inactivity.suspend_confirm') }}">{{ exmtrans('account_inactivity.suspend') }}</button>
                                @else
                                <span class="text-muted small" data-access-review-no-stop="{{ $item->id }}">{{ exmtrans('access_review.stop_needs_inactivity') }}</span>
                                @endif
                            @endif
                        </td>
                        <td>
                            @if($review->isOpen() && !\Exceedone\Exment\Services\AccessReviews::isOwn($item, $me))
                                <input type="text" class="form-control input-sm" name="comment[{{ $item->id }}]" maxlength="2000" value="{{ $item->comment }}">
                            @else
                                {{ $item->comment }}
                            @endif
                            @if(isset($item->decided_at))<div class="small text-muted">{{ $name($item->decided_user_id) }} {{ $item->decided_at->format('Y-m-d') }}</div>@endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @if($review->isOpen())
        <div class="box-footer"><p class="help-block pull-left">{{ exmtrans('access_review.comment_help') }}</p><button type="submit" class="btn btn-primary pull-right" id="access-review-save">{{ trans('admin.save') }}</button></div>
        @endif
    </form>
</div>
