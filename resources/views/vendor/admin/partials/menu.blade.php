@if(Admin::user()->visible($item))
    @if(!isset($item['children']))
        <li data-menu-id="{{ $item['id'] ?? '' }}"@if(!empty($item['site_more_settings'])) class="exment-site-more-settings"@endif>
            @if(admin_is_valid_url($item['uri']))
                <a href="{{ $item['uri'] }}" target="_blank">
            @else
                 <a href="{{ admin_url($item['uri']) }}"@if(!empty($item['nopjax'])) data-nopjax=""@endif>
            @endif
                @php($exmEmoji = \Exceedone\Exment\Services\TableEmoji::ofMenuItem($item)) @if(isset($exmEmoji))<span class="exm-menu-emoji" aria-hidden="true">{{ $exmEmoji }}</span>@else<i class="fa {{$item['icon']}}"></i>@endif
                <span>{{$item['title']}}</span>
            </a>
        </li>
    @else
        <li class="treeview" data-menu-id="{{ $item['id'] ?? '' }}">
            <a href="#">
                <i class="fa {{$item['icon']}}"></i>
                <span>{{$item['title']}}</span>
                <i class="fa fa-angle-left pull-right"></i>
            </a>
            <ul class="treeview-menu">
                @foreach($item['children'] as $item)
                    @include('admin::partials.menu', $item)
                @endforeach
            </ul>
        </li>
    @endif
@endif
