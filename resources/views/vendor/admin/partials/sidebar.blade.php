
{!! \Exceedone\Exment\Form\Widgets\Modal::widgetModalRender() !!}

<aside class="main-sidebar">

    <!-- sidebar: style can be found in sidebar.less -->
    <section class="sidebar">

        <!-- Sidebar user panel (optional) -->
        <div class="user-panel">
            <div class="pull-left image">
                <img src="{{ Admin::user()->display_avatar }}" class="img-circle" alt="User Image">
            </div>
            <div class="pull-left info">
                <p>{{ Admin::user()->name }}</p>
                <p class="small gray">&#064;{{ Admin::user()->user_code }}</p>
            </div>
        </div>

        <!-- search form (Optional) -->
        <!--<form action="#" method="get" class="sidebar-form">
            <div class="input-group">
                <input type="text" name="q" class="form-control" placeholder="Search...">
              <span class="input-group-btn">
                <button type="submit" name="search" id="search-btn" class="btn btn-flat"><i class="fa fa-search"></i>
                </button>
              </span>
            </div>
        </form>-->
        <!-- /.search form -->

        <!-- Sidebar Menu -->
        @php($menuFavorites = \Exceedone\Exment\Services\MenuFavorites::on())
        @if($menuFavorites)
        {{-- the favorites of the menu and its search (ISS00357, Feature management "menu_favorites") --}}
        <div class="exm-menu-search">
            <input type="search" class="form-control input-sm" id="exm-menu-search" placeholder="{{ exmtrans('menu_favorites.search') }}" aria-label="{{ exmtrans('menu_favorites.search') }}" autocomplete="off">
        </div>
        <ul class="sidebar-menu" id="exm-menu-favorites"
            data-toggle-url="{{ admin_url('webapi/menu_favorites/toggle') }}"
            data-ids="{{ json_encode(\Exceedone\Exment\Services\MenuFavorites::ids()) }}"
            data-add="{{ exmtrans('menu_favorites.add') }}" data-remove="{{ exmtrans('menu_favorites.remove') }}">
            <li class="header">{{ exmtrans('menu_favorites.title') }}</li>
            @include('exment::menu_favorites.items', ['items' => \Exceedone\Exment\Services\MenuFavorites::items()])
        </ul>
        {{-- the items used last (stage 5): drawn in the browser from the menu below (menu-favorites.js) --}}
        <ul class="sidebar-menu" id="exm-menu-recent" data-max="{{ \Exceedone\Exment\Services\MenuFavorites::RECENT_MAX }}" hidden>
            <li class="header">{{ exmtrans('menu_favorites.recent') }}</li>
        </ul>
        @endif
        {{-- the site design (ISS03011): the area of this menu, for pjax (vendor/exment/js/site-menu.js) --}}
        @php($siteMenuArea = \Exceedone\Exment\Services\Site\SiteMenu::enabled() ? \Exceedone\Exment\Services\Site\SiteMenu::currentArea() : null)
        <ul class="sidebar-menu" id="exm-sidebar-menu"@if($siteMenuArea) data-exm-area="{{ $siteMenuArea }}"@endif>
            <li class="header">{{ trans('admin.menu') }}</li>

            {!! Exment::sidebarMenuHtml() !!}

            {{-- the site design (ISS03011): the link between the settings and the site --}}
            @if(\Exceedone\Exment\Services\Site\SiteMenu::enabled())
                @php($siteMenuLink = \Exceedone\Exment\Services\Site\SiteMenu::switchLink())
                @if($siteMenuLink)
                <li class="exment-site-area-switch">
                    {{-- the whole page: the menu of the other area is drawn (pjax swaps only the content) --}}
                    <a href="{{ $siteMenuLink['url'] }}" data-nopjax><i class="fa {{ $siteMenuLink['icon'] }}"></i><span>{{ $siteMenuLink['title'] }}</span></a>
                </li>
                @endif
            @endif

        </ul>
        <!-- /.sidebar-menu -->
    </section>
    <!-- /.sidebar -->
</aside>