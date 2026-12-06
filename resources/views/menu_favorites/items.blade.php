{{-- The favorites of the left menu (ISS00357): the items the user marked, in order. --}}
@foreach($items as $item)
    <li data-menu-favorite="{{ $item['id'] }}">
        @if(admin_is_valid_url($item['uri']))
            <a href="{{ $item['uri'] }}" target="_blank">
        @else
            <a href="{{ admin_url($item['uri']) }}">
        @endif
            @php($exmEmoji = \Exceedone\Exment\Services\TableEmoji::ofMenuItem($item)) @if(isset($exmEmoji))<span class="exm-menu-emoji" aria-hidden="true">{{ $exmEmoji }}</span>@else<i class="fa {{ $item['icon'] }}"></i>@endif
            <span>{{ $item['title'] }}</span>
        </a>
    </li>
@endforeach
@if(count($items) === 0)
    <li class="exm-menu-favorites-none"><span>{{ exmtrans('menu_favorites.none') }}</span></li>
@endif
