{{-- "remember this device for N days" (empty when the browsers are not remembered) --}}
@php($rememberUser = \Exment::user())
@if($rememberUser instanceof \Exceedone\Exment\Model\LoginUser && \Exceedone\Exment\Services\Auth2factor\RememberedDevices::available($rememberUser))
            <div class="mb-3 text-center">
                <label class="form-check">
                    <input class="form-check-input" type="checkbox" name="remember_device" value="1" {{ old('remember_device') ? 'checked' : '' }}>
                    {{ exmtrans('2factor.remember_device', ['days' => \Exceedone\Exment\Services\Auth2factor\Auth2factorSettings::rememberDays()]) }}
                </label>
            </div>
@endif
