<?php

namespace Exceedone\Exment\Controllers;

use Illuminate\Http\Request;

/**
 * The places of the three layers that only send on (ISS03105).
 *
 * - "/" of a site whose screens have a prefix and that took the three layers (a new
 *   install: "/app"): to the screens. There the login (not logged in) or the dashboard.
 *   The cookie of the login has the path of the screens, so "/" cannot tell who it is:
 *   the screens decide. 302: when the public top comes (public_site), the browsers have
 *   not kept it.
 * - "<api>/oauth/authorize" of a site whose API is elsewhere: to the consent screen under
 *   the prefix of the screens (it needs the login).
 */
class TopController extends \Illuminate\Routing\Controller
{
    public function home(Request $request): \Illuminate\Http\RedirectResponse
    {
        return redirect()->to(strval(admin_url('/')), 302);
    }

    public function oauthAuthorize(Request $request): \Illuminate\Http\RedirectResponse
    {
        $query = strval($request->getQueryString());
        return redirect()->to(strval(admin_urls('oauth', 'authorize')) . ($query === '' ? '' : '?' . $query), 302);
    }
}
