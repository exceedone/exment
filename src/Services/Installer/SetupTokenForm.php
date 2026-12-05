<?php

namespace Exceedone\Exment\Services\Installer;

/**
 * The setup token asked again on the first setup (/initialize), when the server asks for one
 * (SetupToken) and this browser has not given it yet: for example a site whose tables were made
 * on the command line, or a browser that lost its session when the key of the application was
 * made. Only the token is read here: nothing of the first setup is saved before it is given.
 */
class SetupTokenForm
{
    // @phpstan-ignore-next-line
    public function index()
    {
        return view('exment::install.setup_token', [
            'action' => admin_url('initialize'),
        ]);
    }

    // @phpstan-ignore-next-line
    public function post()
    {
        $request = request();

        if (!SetupToken::matches(strval($request->get('setup_token', '')), SetupToken::expectedHash())) {
            \Log::warning('Exment initialize: a wrong setup token was entered.');
            return redirect(admin_url('initialize'))->withErrors([
                'setup_token' => exmtrans('install.setup_token.wrong'),
            ]);
        }

        SetupToken::pass();
        return redirect(admin_url('initialize'));
    }
}
