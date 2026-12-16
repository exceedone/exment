{{-- "3 ways to start": a system administrator of a site with no table of its own (Services\DashboardGuide).
     Its look, and the height of the box while it is shown: public/vendor/exment/css/dashboard.css. --}}
<div class="exm-first-steps">
    <p><strong>{{ exmtrans('dashboard.first_steps.title') }}</strong><br />{{ exmtrans('dashboard.first_steps.intro') }}</p>
    <ol>
        @foreach($steps as $step)
        <li class="exm-first-step" data-first-step="{{ $step['key'] }}">{{ $step['text'] }} <a href="{{ $step['url'] }}">{{ $step['label'] }}</a></li>
        @endforeach
    </ol>
    <p><small>{{ exmtrans('dashboard.first_steps.note') }}</small></p>
</div>
