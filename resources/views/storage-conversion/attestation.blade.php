{{-- Raw-writer drain / exclusion attestation: every box starts unchecked; the administrator states what was done. --}}
@php $attestBoxId = 'sc-attest-' . bin2hex(random_bytes(4)); @endphp
<fieldset class="border p-2 mb-2" id="{{ $attestBoxId }}">
    <legend class="fs-6">{{ exmtrans('storage_conversion.attestation') }}</legend>
    {{-- shown when the form cannot be sent (a box or the text is missing); the server answers the same sentence --}}
    <div class="alert alert-warning py-2 mb-2 sc-attest-missing" role="alert" hidden>{{ exmtrans('storage_conversion.attest_incomplete') }}</div>
    <p class="text-muted"><small>{{ exmtrans('storage_conversion.attestation_help') }}</small></p>
    @foreach($codes as $code)
        <div class="form-check">
            <input type="checkbox" class="form-check-input" id="attest_{{ $code }}" name="attest_{{ $code }}" value="1" required>
            <label class="form-check-label" for="attest_{{ $code }}">{{ exmtrans('storage_conversion.attest_' . $code) }}</label>
        </div>
    @endforeach
    <label class="form-label mt-2" for="attest_measures">{{ exmtrans('storage_conversion.attest_measures') }}</label>
    <textarea id="attest_measures" name="attest_measures" class="form-control" rows="2" required>{{ old('attest_measures') }}</textarea>
</fieldset>
<script>
(function () {
    // by its id: the admin's PJAX runs this script outside its place in the page
    var box = document.getElementById(@json($attestBoxId));
    if (!box) {
        return;
    }
    var line = box.querySelector('.sc-attest-missing');
    var fields = box.querySelectorAll('input[required], textarea[required]');
    var update = function () {
        for (var i = 0; i < fields.length; i++) {
            if ((fields[i].type === 'checkbox' && !fields[i].checked) || (fields[i].type !== 'checkbox' && fields[i].value.trim() === '')) {
                return;
            }
        }
        line.hidden = true;
    };
    for (var i = 0; i < fields.length; i++) {
        // the browser refused to send the form: say what is missing at the top of the step
        fields[i].addEventListener('invalid', function () {
            line.hidden = false;
        });
        fields[i].addEventListener('input', update);
        fields[i].addEventListener('change', update);
    }
})();
</script>
