{{-- "3 ways to start": a system administrator of a site with no table of its own (Services\DashboardGuide). --}}
<div class="exm-first-steps" style="margin-bottom: 16px; padding-bottom: 12px; border-bottom: 1px solid rgba(128, 128, 128, .3);">
    <p><strong>{{ exmtrans('dashboard.first_steps.title') }}</strong><br />{{ exmtrans('dashboard.first_steps.intro') }}</p>
    <ol style="padding-left: 1.5em;">
        @foreach($steps as $step)
        <li class="exm-first-step" data-first-step="{{ $step['key'] }}" style="margin-bottom: 6px;">{{ $step['text'] }} <a href="{{ $step['url'] }}">{{ $step['label'] }}</a></li>
        @endforeach
    </ol>
    <p><small>{{ exmtrans('dashboard.first_steps.note') }}</small></p>
</div>
