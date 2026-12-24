{{-- what a conversion does not see by itself; the lines of a database only where it is used --}}
<ul class="text-muted small mb-2 sc-before-you-begin">
    @foreach(\Exceedone\Exment\Services\Storage\StorageConversionStatus::beforeYouBegin() as $line)
        <li>{{ exmtrans('storage_conversion.before_' . $line) }}</li>
    @endforeach
</ul>
