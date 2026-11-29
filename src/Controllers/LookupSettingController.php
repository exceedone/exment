<?php

namespace Exceedone\Exment\Controllers;

use ExmentAdminCore\Admin\Layout\Content;
use ExmentAdminCore\Admin\Widgets\Form as WidgetForm;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DemoMode;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Lookup\Lookup;
use Exceedone\Exment\Services\Lookup\PostalImporter;
use Illuminate\Http\Request;

/**
 * The settings of the postal code, the company search and the invoice number check
 * (Services\Lookup): where the postal codes come from (the data kept on the server, or the API
 * of Japan Post and its credentials), and the application ID of the Web-API of the National Tax
 * Agency.
 *
 * The secrets (the secret key of Japan Post, the application ID) are kept encrypted and never
 * put back on the page: a new one replaces the one kept, an empty box keeps it.
 *
 * Only the system administrators (Auth\Permission), and only while one of the features is used.
 */
class LookupSettingController extends SystemSettingPageControllerBase
{
    /** The secrets of the page (saved by the page itself, not with the others). */
    public const SECRETS = ['lookup_japanpost_secret_key', 'lookup_nta_app_id'];

    public function __construct()
    {
        $this->setPageInfo(exmtrans('lookup.setting.header'), exmtrans('lookup.setting.header'), exmtrans('lookup.setting.description'), 'fa-map-marker');
    }

    protected function uri(): string
    {
        return 'lookup_setting';
    }

    protected function group(): string
    {
        return 'lookup';
    }

    protected function title(): string
    {
        return exmtrans('lookup.setting.header');
    }

    /**
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        static::denyUnlessUsed($request);
        return parent::index($request, $content);
    }

    /**
     * @return \Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector
     */
    public function post(Request $request)
    {
        static::denyUnlessUsed($request);
        return parent::post($request);
    }

    /**
     * Not found while none of the features is used.
     */
    protected static function denyUnlessUsed(Request $request): void
    {
        if (!Lookup::anyEnabled()) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(Features::deny(Lookup::POSTAL_FEATURE, $request));
        }
    }

    protected function setFields(WidgetForm $form): void
    {
        $form->descriptionHtml(esc_html(exmtrans('lookup.setting.help')) . ' <a href="' . esc_html(getManualUrl('lookup')) . '" target="_blank" rel="noopener">' . esc_html(exmtrans('feature.manual')) . '</a>');

        // ---- the postal code
        $form->exmheader(exmtrans('lookup.setting.postal_header'))->hr();
        $form->select('lookup_postal_source', exmtrans('lookup.setting.lookup_postal_source'))
            ->options([
                Lookup::SOURCE_LOCAL => exmtrans('lookup.setting.sources.local'),
                Lookup::SOURCE_JAPANPOST_API => exmtrans('lookup.setting.sources.japanpost_api'),
            ])
            ->rules(['nullable', 'in:' . Lookup::SOURCE_LOCAL . ',' . Lookup::SOURCE_JAPANPOST_API])
            ->disableClear()
            ->default(Lookup::SOURCE_LOCAL)
            ->help(exmtrans('lookup.setting.help_lookup_postal_source'));

        $form->switchbool('lookup_postal_auto_update', exmtrans('lookup.setting.lookup_postal_auto_update'))
            ->help(exmtrans('lookup.setting.help_lookup_postal_auto_update'));
        $form->switchbool('lookup_postal_office', exmtrans('lookup.setting.lookup_postal_office'))
            ->help(exmtrans('lookup.setting.help_lookup_postal_office'));

        $importedAt = strval(System::lookup_postal_imported_at());
        $state = $importedAt === ''
            ? exmtrans('lookup.setting.postal_not_imported')
            : exmtrans('lookup.setting.postal_imported', ['date' => $importedAt, 'rows' => number_format(intval(System::lookup_postal_rows()))]);
        $error = strval(System::lookup_postal_last_error());
        $running = PostalImporter::runningSince();
        $unavailable = static::importUnavailable();
        $button = '<button type="button" class="btn btn-sm btn-primary" id="lookup_postal_import_now" data-url="' . esc_html(admin_url('lookup_setting/import')) . '"'
            . ($unavailable === null ? '' : ' disabled') . '>' . esc_html(exmtrans('lookup.setting.import_now')) . '</button>';
        $form->descriptionHtml(
            '<p>' . esc_html($state) . '</p>'
            . ($error === '' ? '' : '<p class="text-danger">' . esc_html(exmtrans('lookup.setting.postal_last_error', ['error' => $error])) . '</p>')
            . ($running === null ? '' : '<p class="text-info"><i class="fa fa-spinner fa-spin"></i> ' . esc_html(exmtrans('lookup.setting.import_running', ['time' => $running])) . '</p>')
            . '<p>' . $button . ($unavailable === null ? '' : ' <span class="text-muted small">' . esc_html(static::unavailableText($unavailable)) . '</span>') . '</p>'
            . '<p class="text-muted small">' . esc_html(exmtrans('lookup.setting.backup_note')) . '</p>'
            . '<p>' . esc_html(exmtrans('lookup.setting.postal_import_help')) . '</p>'
            . '<pre>php artisan exment:postal-import' . "\n" . 'php artisan exment:postal-import --file=/path/to/ken_all.zip</pre>'
        );
        // the button asks by ajax, then the page is shown again (the state of the import)
        \Admin::script(<<<'EOT'
$('#lookup_postal_import_now').off('click').on('click', function () {
    var $button = $(this);
    $button.prop('disabled', true);
    $.ajax({ url: $button.data('url'), method: 'POST', dataType: 'json', data: { _token: LA.token } })
        .always(function (data) {
            var json = (data && data.responseJSON) ? data.responseJSON : data;
            var ok = !!(json && json.result === true);
            toastr[ok ? 'success' : 'error']((json && json.message) || 'error');
            setTimeout(function () { window.location.reload(); }, 1500);
        });
});
EOT);

        // the API of Japan Post
        $apiFilter = strval(json_encode(['key' => 'lookup_postal_source', 'value' => [Lookup::SOURCE_JAPANPOST_API]]));
        $form->descriptionHtml(esc_html(exmtrans('lookup.setting.japanpost_help')))
            ->attribute(['data-filter' => $apiFilter]);
        $form->text('lookup_japanpost_client_id', exmtrans('lookup.setting.lookup_japanpost_client_id'))
            ->rules(['nullable', 'max:300'])
            ->attribute(['data-filter' => $apiFilter]);
        $this->secretFields($form, 'lookup_japanpost_secret_key', $apiFilter);
        $form->text('lookup_japanpost_forwarded_for', exmtrans('lookup.setting.lookup_japanpost_forwarded_for'))
            ->rules(['nullable', 'ip'])
            ->help(exmtrans('lookup.setting.help_lookup_japanpost_forwarded_for'))
            ->attribute(['data-filter' => $apiFilter]);

        // ---- the National Tax Agency
        $form->exmheader(exmtrans('lookup.setting.nta_header'))->hr();
        $form->descriptionHtml(esc_html(exmtrans('lookup.setting.nta_help')));
        // the terms of use of the two Web-APIs (article 6): where the information comes from
        $form->descriptionHtml(
            '<p class="text-muted small exment-lookup-notice">' . esc_html(exmtrans('lookup.notice.corporate')) . '</p>'
            . '<p class="text-muted small exment-lookup-notice">' . esc_html(exmtrans('lookup.notice.invoice')) . '</p>'
        );
        $this->secretFields($form, 'lookup_nta_app_id', null);
    }

    /**
     * Why "Import now" cannot start (null: it can): api (the API is used), off (the feature),
     * running, demo.
     */
    public static function importUnavailable(): ?string
    {
        if (DemoMode::enabled()) {
            return 'demo';
        }
        if (!Lookup::postalEnabled()) {
            return 'off';
        }
        if (Lookup::postalSource() === Lookup::SOURCE_JAPANPOST_API) {
            return 'api';
        }
        if (PostalImporter::runningSince() !== null) {
            return 'running';
        }
        return null;
    }

    protected static function unavailableText(string $reason): string
    {
        return strval(exmtrans('lookup.setting.import_unavailable.' . $reason));
    }

    /**
     * "Import now": the import of the command (php artisan exment:postal-import), started in the
     * background when PHP may start a process, else run here. One at a time (PostalImporter::LOCK).
     * Answers JSON (the button asks it by ajax).
     */
    public function import(Request $request): \Illuminate\Http\JsonResponse
    {
        static::denyUnlessUsed($request);
        $reason = static::importUnavailable();
        if ($reason !== null) {
            return response()->json(['result' => false, 'message' => static::unavailableText($reason)], 409);
        }
        try {
            $started = (static::$launcher ?? function (): bool {
                return static::launch();
            })();
        } catch (\Throwable $ex) {
            \Log::warning('[Exment] the postal code import was not started: ' . $ex->getMessage());
            $started = false;
        }
        if (!$started) {
            return response()->json(['result' => false, 'message' => exmtrans('lookup.setting.import_not_started')], 500);
        }
        return response()->json(['result' => true, 'message' => exmtrans('lookup.setting.import_started')]);
    }

    /** @var (\Closure(): bool)|null what starts the import (a test sets it) */
    public static ?\Closure $launcher = null;

    /**
     * Start the import: in the background (the command), or here when PHP may not start a
     * process (it waits for the end).
     */
    protected static function launch(): bool
    {
        if (\Exceedone\Exment\Services\ScheduledJobs\ScheduledJobs::processAvailable()) {
            $php = \Exceedone\Exment\Services\SystemRequire\Tuning\CliPhp::path();
            $command = $php . ' ' . escapeshellarg(base_path('artisan')) . ' exment:postal-import';
            $line = windows_os()
                ? 'start /b cmd /c "' . $command . ' > NUL 2>&1"'
                : $command . ' > /dev/null 2>&1 &';
            \Symfony\Component\Process\Process::fromShellCommandline($line, base_path(), null, null, null)->run();
            return true;
        }
        @set_time_limit(0);
        return \Artisan::call('exment:postal-import') === 0;
    }

    /**
     * A secret: whether it is set, a box for a new one, and a switch to clear it.
     */
    protected function secretFields(WidgetForm $form, string $name, ?string $filter): void
    {
        $attributes = $filter === null ? [] : ['data-filter' => $filter];
        $form->display($name . '_state', exmtrans('lookup.setting.' . $name))
            ->default(is_nullorempty(System::{$name}()) ? exmtrans('lookup.setting.secret_unset') : exmtrans('lookup.setting.secret_set'))
            ->attribute($attributes);
        $form->password($name . '_new', exmtrans('lookup.setting.secret_new', ['name' => exmtrans('lookup.setting.' . $name)]))
            ->default('')
            ->rules(['nullable', 'max:1000'])
            ->attribute(array_merge($attributes, ['autocomplete' => 'new-password']));
        $form->switchbool($name . '_clear', exmtrans('lookup.setting.secret_clear', ['name' => exmtrans('lookup.setting.' . $name)]))
            ->default(false)
            ->attribute($attributes);
    }

    /**
     * The settings of the page, then the secrets: a new one, or cleared, or kept.
     *
     * @param mixed $group
     * @param bool $initialize
     * @param bool $validateUser
     * @return mixed
     */
    protected function postInitializeForm(Request $request, $group = null, $initialize = false, $validateUser = false)
    {
        $result = parent::postInitializeForm($request, $group, $initialize, $validateUser);
        if ($result !== true || DemoMode::enabled()) {
            return $result;
        }
        foreach (static::SECRETS as $secret) {
            $new = trim(strval($request->input($secret . '_new')));
            if ($new !== '') {
                System::{$secret}($new);
            } elseif (boolval($request->input($secret . '_clear'))) {
                System::{$secret}(null);
            }
        }
        System::clearCache();
        return true;
    }
}
