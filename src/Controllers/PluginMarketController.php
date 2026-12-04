<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\DemoMode;
use Exceedone\Exment\Services\PluginDistribution\BundledPlugins;
use Exceedone\Exment\Services\PluginDistribution\MarketClient;
use Exceedone\Exment\Services\PluginDistribution\MarketSource;
use Exceedone\Exment\Services\PluginDistribution\ReleaseException;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The plugin market (ISS00420): the free plugins of MarketSource whose records are signed by a
 * trusted key, installed, updated or taken back to the version before by a system administrator,
 * each after a page of confirmation. Only with the feature "plugin_market" (off at first), not
 * when the server turns off the upload of plugins (plugin_upload_enabled).
 */
class PluginMarketController extends AdminControllerBase
{
    public const ACTIONS = ['install', 'update', 'rollback'];

    public function __construct()
    {
        $this->setPageInfo(exmtrans('plugin_market.header'), exmtrans('plugin_market.header'), exmtrans('plugin_market.description'), 'fa-shopping-bag');
    }

    /**
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        static::onlyAdministrators();
        $this->AdminContent($content);
        $market = MarketClient::releases();
        $content->row(view('exment::plugin_market.index', [
            'rows' => static::rows(),
            'error' => $market['error'],
            'unusable' => count($market['unusable']),
            'checkedAt' => \Exceedone\Exment\Services\UserTimezone::display(\Carbon\Carbon::createFromTimestamp($market['checked_at']), 'Y-m-d H:i'),
            'source' => parse_url(MarketSource::listUrl(), PHP_URL_HOST),
            'uploadOff' => !static::uploadEnabled(),
            'refreshUrl' => admin_urls('plugin_market', 'refresh'),
        ]));
        return $content;
    }

    /**
     * "Check now": read the market again.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function refresh(Request $request)
    {
        static::onlyAdministrators();
        MarketClient::releases(true);
        return redirect(admin_url('plugin_market'));
    }

    /**
     * The page of confirmation of a change.
     *
     * @return Content|\Illuminate\Http\RedirectResponse
     */
    public function confirm(Request $request, Content $content, string $uuid, string $action)
    {
        static::onlyAdministrators();
        $row = static::row($uuid);
        if (is_null($row) || !in_array($action, $row['actions'], true)) {
            admin_toastr(exmtrans('plugin_market.not_found'), 'error');
            return redirect(admin_url('plugin_market'));
        }
        $this->AdminContent($content);
        $content->row(view('exment::plugin_market.confirm', [
            'row' => $row,
            'action' => $action,
            'runUrl' => admin_urls('plugin_market', $uuid, $action),
            'backUrl' => admin_url('plugin_market'),
        ]));
        return $content;
    }

    /**
     * Make the change confirmed: download and check the release, then install it (install,
     * update), or go back to the version kept before (rollback).
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function run(Request $request, string $uuid, string $action)
    {
        static::onlyAdministrators();
        if (DemoMode::enabled()) {
            admin_toastr(DemoMode::message(), 'error');
            return redirect(admin_url('plugin_market'));
        }
        if (!static::uploadEnabled()) {
            admin_toastr(exmtrans('plugin_market.upload_off'), 'error');
            return redirect(admin_url('plugin_market'));
        }
        $row = static::row($uuid);
        if (is_null($row) || !in_array($action, $row['actions'], true)) {
            admin_toastr(exmtrans('plugin_market.not_found'), 'error');
            return redirect(admin_url('plugin_market'));
        }
        $zip = null;
        try {
            if ($action === 'rollback') {
                $plugin = BundledPlugins::rollback($uuid);
            } else {
                $zip = MarketClient::download($row['record']);
                $plugin = BundledPlugins::installFromMarket($row['record'], $zip);
            }
            \Log::info('[Exment] the plugin market: ' . $action . ' ' . $uuid . ' ' . strval($plugin->version) . ' by user ' . strval(\Exment::getUserId()));
            admin_toastr(admin_html_message(exmtrans($action === 'rollback' ? 'plugin_distribution.rolled_back' : 'plugin_distribution.installed', [
                'name' => esc_html($plugin->plugin_view_name),
                'version' => esc_html($plugin->version),
            ])));
        } catch (\Throwable $e) {
            \Log::warning('[Exment] the plugin market ' . $action . ' ' . $uuid . ': ' . $e->getMessage());
            admin_toastr(admin_html_message(esc_html($e instanceof ReleaseException || $e instanceof \RuntimeException ? $e->getMessage() : exmtrans('plugin_distribution.error_install'))), 'error');
        } finally {
            if (is_string($zip)) {
                @unlink($zip);
            }
        }
        return redirect(admin_url('plugin_market'));
    }

    /**
     * The plugins of the market for this site, with what is installed and what may be done.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function rows(): array
    {
        $rows = [];
        foreach (MarketClient::available() as $uuid => $records) {
            $record = $records[0];
            $plugin = BundledPlugins::installed(strval($uuid));
            $installed = isset($plugin) ? strval($plugin->version) : null;
            $previous = isset($installed) ? BundledPlugins::previousVersion(strval($uuid), $installed) : null;
            if (is_null($installed)) {
                $status = 'not_installed';
            } else {
                $compare = version_compare(strval($record['version']), $installed);
                $status = $compare > 0 ? 'update' : ($compare < 0 ? 'newer' : 'installed');
            }
            $actions = [];
            if ($status === 'not_installed') {
                $actions[] = 'install';
            } elseif ($status === 'update') {
                $actions[] = 'update';
            }
            if (isset($previous)) {
                $actions[] = 'rollback';
            }
            $rows[] = [
                'uuid' => strval($uuid),
                'name' => isset($plugin) ? strval($plugin->plugin_view_name) : strval($record['name']),
                'version' => strval($record['version']),
                'installed' => $installed,
                'previous' => $previous,
                'status' => $status,
                'security' => boolval($record['security'] ?? false),
                // the installed version taken back or with a hole in its safety (a signed advisory)
                'advisories' => isset($installed) ? MarketClient::advisoriesOf(strval($uuid), $installed) : [],
                'actions' => $actions,
                'record' => $record,
                'confirmUrl' => function (string $action) use ($uuid): string {
                    return admin_urls('plugin_market', strval($uuid), $action);
                },
            ];
        }
        // an installed plugin an advisory is about, with no version offered now: shown too, to
        // go back to the version before when there is one
        $shown = array_column($rows, 'uuid');
        foreach (MarketClient::affected() as $item) {
            if (in_array($item['uuid'], $shown, true)) {
                continue;
            }
            $shown[] = $item['uuid'];
            $previous = BundledPlugins::previousVersion($item['uuid'], $item['installed']);
            $uuid = $item['uuid'];
            $rows[] = [
                'uuid' => $uuid,
                'name' => $item['name'],
                'version' => null,
                'installed' => $item['installed'],
                'previous' => $previous,
                'status' => 'no_version',
                'security' => false,
                'advisories' => MarketClient::advisoriesOf($uuid, $item['installed']),
                'actions' => isset($previous) ? ['rollback'] : [],
                'record' => null,
                'confirmUrl' => function (string $action) use ($uuid): string {
                    return admin_urls('plugin_market', $uuid, $action);
                },
            ];
        }
        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected static function row(string $uuid): ?array
    {
        foreach (static::rows() as $row) {
            if ($row['uuid'] === strtolower($uuid)) {
                return $row;
            }
        }
        return null;
    }

    protected static function uploadEnabled(): bool
    {
        return boolval(config('exment.plugin_upload_enabled', true));
    }

    protected static function onlyAdministrators(): void
    {
        $user = \Exment::user();
        if (!isset($user) || !$user->isAdministrator()) {
            abort(403);
        }
    }
}
