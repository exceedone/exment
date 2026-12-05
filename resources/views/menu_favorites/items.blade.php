{{-- The favorites of the left menu (ISS00357): the items the user marked, in order. --}}
@foreach($items as $item)
    <li data-menu-favorite="{{ $item['id'] }}">
        @if(admin_is_valid_url($item['uri']))
            <a href="{{ $item['uri'] }}" target="_blank">
        @else
            <a href="{{ admin_url($item['uri']) }}">
        @endif
            <i class="fa {{ $item['icon'] }}"></i>
            <span>{{ $item['title'] }}</span>
        </a>
    </li>
@endforeach
@if(count($items) === 0)
    <li class="exm-menu-favorites-none"><span>{{ exmtrans('menu_favorites.none') }}</span></li>
@endif
