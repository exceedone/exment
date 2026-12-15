@if(!empty($steps))
@include('exment::dashboard.system.first_steps', ['steps' => $steps])
@endif
<p>
    {{ exmtrans('dashboard.guideline.intro') }}
    <br />{{ exmtrans('dashboard.guideline.intro_more') }}
</p>
<p>・{{ exmtrans('dashboard.guideline.official_site') }}: <a href="https://exment.net/" target="_blank">{{ exmtrans('dashboard.guideline.here') }}</a></p>
<p>・GitHub: <a href="https://github.com/exceedone/exment" target="_blank">{{ exmtrans('dashboard.guideline.here') }}</a></p>
<p>・{{ exmtrans('dashboard.guideline.document') }}: <a href="https://exment.net/docs/#/" target="_blank">{{ exmtrans('dashboard.guideline.here') }}</a></p>
