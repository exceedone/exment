<h2 class="col-md-10 col-md-offset-1 text-center">
{{ exmtrans('common.error') }}
</h2>

<div class="error_text col-md-10 col-md-offset-1">
{{ $message }}
</div>

<div class="error_link col-md-10 col-md-offset-1">
{{-- the way back of the browser: the form is there as it was typed --}}
<a href="javascript:history.back();">{{ exmtrans('common.back') }}</a>
</div>
