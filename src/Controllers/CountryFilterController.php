<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\CountryFilter\CountryData;
use Exceedone\Exment\Services\CountryFilter\CountryFilter;
use Exceedone\Exment\Services\CountryFilter\Htaccess;
use Exceedone\Exment\Services\IpAddress;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The access by country (ISS00103), for the system administrators while the feature is on: the
 * settings, the address of the one who looks and its country, the data of the countries, and the
 * requests stopped today. A setting that would stop the one who saves it is not saved, unless it
 * is said in so many words.
 */
class CountryFilterController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('country_filter.header'), exmtrans('country_filter.header'), exmtrans('country_filter.description'), 'fa-globe');
    }

    protected static function guard(): void
    {
        $user = \Exment::user();
        if (!isset($user) || !$user->isAdministrator()) {
            abort(403);
        }
    }

    public function index(Request $request, Content $content): Content
    {
        static::guard();
        Htaccess::removeWhenDisabled();
        $settings = CountryFilter::settings();
        $meta = CountryData::meta();
        $mine = CountryFilter::country($request->ip());
        $codes = $meta['countries'];
        if (count($codes) === 0) {
            // no data of the ranges yet: all the countries known by name, to be chosen before it
            // comes (nothing is stopped until then)
            $codes = CountryFilter::knownCodes();
        }
        // the names in the language of the page, sorted by them; the codes are what is saved
        $countries = CountryFilter::labels(array_merge($codes, $settings['countries'], ['JP']));
        $this->AdminContent($content);
        // shown to the viewer only (not kept)
        $viewerIp = $request->ip();
        $content->row(view('exment::country_filter.index', [
            'settings' => $settings,
            'countries' => $countries,
            'meta' => $meta,
            'madeAt' => CountryData::madeAtText($meta['made_at']),
            'hasData' => CountryData::exists(),
            'ip' => $viewerIp,
            'mine' => $mine,
            'mineLabel' => isset($mine) ? CountryFilter::label($mine) : null,
            'japan' => CountryFilter::name('JP'),
            'active' => CountryFilter::active(),
            'disabledByServer' => boolval(config('exment.country_filter.disabled', false)),
            'blockedToday' => CountryFilter::countToday(),
            'failures' => intval(\Exceedone\Exment\Model\System::country_filter_failures()),
            'trustsEveryProxy' => CountryFilter::trustsEveryProxy(),
            'htaccess' => Htaccess::last(),
            'htaccessCanSay' => Htaccess::canSay($settings),
            'apache' => Htaccess::isApache(strval($request->server->get('SERVER_SOFTWARE', ''))),
            'inside' => CountryFilter::isInside($request->ip()),
            'checks' => array_slice(\Exceedone\Exment\Services\CountryFilter\CountryFilterChecks::history(), 0, 7),
            'ownRules' => \Exceedone\Exment\Services\CountryFilter\CountryFilterChecks::ownRules($settings),
            'seen' => \Exceedone\Exment\Services\CountryFilter\CountryFilterChecks::seenMap(),
        ]));
        return $content;
    }

    public function save(Request $request): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        $request->validate([
            'countries' => 'array',
            'countries.*' => 'string|regex:/^[A-Za-z]{2}$/',
            'scope' => 'required|in:' . implode(',', CountryFilter::SCOPES),
            'target' => 'nullable|in:' . implode(',', CountryFilter::TARGETS),
            'ips' => 'nullable|string|max:20000',
        ]);
        $invalid = IpAddress::invalidRules(strval($request->get('ips', '')), false);
        if (count($invalid) > 0) {
            return back()->withInput()->withErrors(['ips' => exmtrans('country_filter.invalid_ips', ['ips' => implode(', ', array_slice($invalid, 0, 5))])]);
        }
        $values = [
            'on' => boolval($request->get('on', false)),
            'countries' => array_values(array_unique(array_map('strtoupper', (array)$request->get('countries', [])))),
            'unknown' => boolval($request->get('unknown', false)),
            'ips' => strval($request->get('ips', '')),
            'scope' => strval($request->get('scope')),
            'target' => strval($request->get('target') ?: 'laravel'),
        ];
        // .htaccess: only under Apache
        if ($values['target'] === 'htaccess' && !Htaccess::isApache(strval($request->server->get('SERVER_SOFTWARE', '')))) {
            return back()->withInput()->withErrors(['target' => exmtrans('country_filter.htaccess.not_apache')]);
        }
        if ($values['on'] && count($values['countries']) === 0) {
            return back()->withInput()->withErrors(['countries' => exmtrans('country_filter.no_countries')]);
        }
        // not to shut oneself out: the address of the one who saves must pass (where the pages are
        // stopped), unless it was said in so many words
        if ($values['on'] && CountryData::exists() && CountryFilter::covers('web', $values['scope'])
            && !CountryFilter::passes($request->ip(), $values, strval($request->server->get('REMOTE_ADDR', ''))) && !boolval($request->get('confirm_self', false))) {
            $mine = CountryFilter::country($request->ip());
            // told to the one who saves (not kept)
            $viewerIp = strval($request->ip());
            return back()->withInput()->withErrors(['countries' => exmtrans('country_filter.self_blocked', [
                'ip' => $viewerIp, 'country' => isset($mine) ? CountryFilter::label($mine) : exmtrans('country_filter.unknown_country'),
            ])])->with('country_filter_confirm', true);
        }
        CountryFilter::save($values);
        $settings = CountryFilter::settings();
        if ($settings['target'] === 'htaccess' || !is_null(Htaccess::current())) {
            $result = Htaccess::write($settings);
            if (!$result['ok']) {
                admin_toastr(exmtrans('country_filter.htaccess.messages.' . $result['message'], [
                    'blocks' => number_format(intval(Htaccess::last()['blocks'] ?? 0)), 'max' => number_format(Htaccess::maxBlocks()),
                ]), 'error');
                return redirect()->to(admin_url('country_filter'));
            }
        }
        admin_toastr(exmtrans('common.message.success_execute'));
        return redirect()->to(admin_url('country_filter'));
    }

    public function update(Request $request): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        if (CountryFilter::update()) {
            admin_toastr(exmtrans('country_filter.updated'));
        } else {
            admin_toastr(exmtrans('country_filter.update_failed'), 'error');
        }
        return redirect()->to(admin_url('country_filter'));
    }
}
