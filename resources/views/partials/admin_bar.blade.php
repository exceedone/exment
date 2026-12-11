{{--
    The bar at the very top of the screens (feature "admin_bar", Services\Site\AdminBar).
    The same markup is in tools/mockups/admin-bar.html (the pictures of the design): change both.
--}}
<nav id="{{ $id }}" class="exm-admin-bar" aria-label="{{ exmtrans('admin_bar.label') }}">
    <a href="{{ $home['url'] }}" class="exm-ab-home" title="{{ $home['label'] }}">
        <i class="fa fa-cube" aria-hidden="true"></i><span class="exm-ab-text">{{ $home['label'] }}</span>
    </a>

    <ul class="exm-ab-layers" aria-label="{{ exmtrans('admin_bar.layers') }}">
        @foreach($layers as $layer)
        <li>
            <a href="{{ $layer['url'] }}" class="exm-ab-layer exm-ab-layer-{{ $layer['key'] }}" title="{{ $layer['label'] }}"
                @if($layer['current']) aria-current="page" @endif>
                <i class="fa {{ $layer['icon'] }}" aria-hidden="true"></i><span class="exm-ab-text">{{ $layer['label'] }}</span>
            </a>
        </li>
        @endforeach
    </ul>

    @if(count($new_items) > 0)
    <div class="exm-ab-menu exm-ab-new">
        <button type="button" class="exm-ab-button" aria-expanded="false" aria-controls="{{ $id }}-new" title="{{ exmtrans('admin_bar.new_label') }}">
            <i class="fa fa-plus" aria-hidden="true"></i><span class="exm-ab-text">{{ exmtrans('admin_bar.new') }}</span>
        </button>
        <ul id="{{ $id }}-new" class="exm-ab-dropdown" aria-label="{{ exmtrans('admin_bar.new_label') }}" hidden>
            @foreach($new_items as $item)
            <li><a href="{{ $item['url'] }}"><i class="fa {{ $item['icon'] }}" aria-hidden="true"></i>{{ $item['label'] }}</a></li>
            @endforeach
        </ul>
    </div>
    @endif

    @if(isset($edit))
    <a href="{{ $edit['url'] }}" class="exm-ab-edit" title="{{ $edit['label'] }}">
        <i class="fa fa-pencil" aria-hidden="true"></i><span class="exm-ab-text">{{ $edit['label'] }}</span>
    </a>
    @endif

    <div class="exm-ab-menu exm-ab-user">
        <button type="button" class="exm-ab-button" aria-expanded="false" aria-controls="{{ $id }}-user" title="{{ exmtrans('admin_bar.user_menu') }}">
            @if($user['avatar'] !== '')
            <img src="{{ $user['avatar'] }}" class="exm-ab-avatar" alt="">
            @else
            <i class="fa fa-user" aria-hidden="true"></i>
            @endif
            <span class="exm-ab-text">{{ $user['name'] }}</span>
            <span class="sr-only">{{ exmtrans('admin_bar.user_menu') }}</span>
        </button>
        <ul id="{{ $id }}-user" class="exm-ab-dropdown exm-ab-dropdown-end" aria-label="{{ exmtrans('admin_bar.user_menu') }}" hidden>
            @if(isset($user['setting_url']))
            <li><a href="{{ $user['setting_url'] }}"><i class="fa fa-user-circle" aria-hidden="true"></i>{{ trans('admin.setting') }}</a></li>
            @endif
            <li><a href="{{ $user['logout_url'] }}" data-nopjax><i class="fa fa-sign-out" aria-hidden="true"></i>{{ trans('admin.logout') }}</a></li>
        </ul>
    </div>
</nav>
