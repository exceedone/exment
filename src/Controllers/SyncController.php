<?php

namespace Exceedone\Exment\Controllers;

use Carbon\Carbon;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\SyncConnection;
use Exceedone\Exment\Model\SyncLink;
use Exceedone\Exment\Model\SyncMapping;
use Exceedone\Exment\Model\SyncReview;
use Exceedone\Exment\Model\SyncRun;
use Exceedone\Exment\Services\Sync\SyncConnectors;
use Exceedone\Exment\Services\Sync\SyncEngine;
use Exceedone\Exment\Services\Sync\SyncOAuth;
use Exceedone\Exment\Services\Sync\SyncOAuthPkce;
use Exceedone\Exment\Services\Sync\SyncSecrets;
use Exceedone\Exment\Services\Sync\RemoteField;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The page "Sync" of the data sync (ISS00113): the connections, the mappings, the runs. The
 * system administrators only, while the feature is used (Features, "data_sync"). Every change and
 * run is in the operation log (the posts of this page); a secret is never put on the page again.
 */
class SyncController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('sync.header'), exmtrans('sync.header'), exmtrans('sync.description'), 'fa-refresh');
    }

    public function index(Request $request, Content $content): Content
    {
        static::guard();
        $this->AdminContent($content);
        $connections = SyncConnection::query()->orderBy('id')->get();
        $mappings = SyncMapping::query()->orderBy('id')->get()->groupBy('sync_connection_id');
        $lastRuns = SyncRun::query()->whereIn('id', SyncRun::query()->selectRaw('max(id)')->groupBy('sync_mapping_id'))->get()->keyBy('sync_mapping_id');
        $content->row(view('exment::sync.index', [
            'connections' => $connections,
            'mappings' => $mappings,
            'lastRuns' => $lastRuns,
            'connectors' => SyncConnectors::options(),
            'appKeyWarning' => SyncSecrets::usesAppKey(),
            'tables' => static::tables(),
        ]));
        return $content;
    }

    public function connection(Request $request, Content $content, ?string $id = null): Content
    {
        static::guard();
        $this->AdminContent($content);
        $connection = isset($id) ? SyncConnection::query()->findOrFail($id) : new SyncConnection(['connector' => strval($request->get('connector'))]);
        $connector = SyncConnectors::get($connection->connector);
        if (!isset($connector)) {
            abort(404);
        }
        $content->row(view('exment::sync.connection', [
            'connection' => $connection,
            'connector' => $connector,
            'appKeyWarning' => SyncSecrets::usesAppKey(),
            'old' => $request->old(),
        ]));
        return $content;
    }

    public function saveConnection(Request $request, ?string $id = null): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        $connection = isset($id) ? SyncConnection::query()->findOrFail($id) : new SyncConnection(['connector' => strval($request->get('connector'))]);
        $connector = SyncConnectors::get($connection->connector);
        if (!isset($connector)) {
            abort(404);
        }
        $name = trim(strval($request->get('name')));
        if ($name === '' || mb_strlen($name) > 100) {
            admin_toastr(exmtrans('sync.message.name_required'), 'error');
            return back()->withInput($request->except(array_map(fn ($field) => 'sync_' . $field . '_secret', array_keys($connector->secretFields()))));
        }
        $connection->name = $name;
        // what the OAuth flow wrote (oauth_connected_at, oauth_scopes) is not a field of the form: kept (those only)
        $settings = array_intersect_key((array) $connection->settings, array_flip(static::OAUTH_SETTINGS));
        foreach (array_keys($connector->settingFields()) as $field) {
            $settings[$field] = trim(strval($request->get('settings_' . $field)));
        }
        $connection->settings = $settings;
        // a secret: a new one replaces it, an empty box keeps it, the switch removes it
        foreach (array_keys($connector->secretFields()) as $field) {
            $new = strval($request->get('sync_' . $field . '_secret'));
            if (trim($new) !== '') {
                $connection->setSecret($field, trim($new));
            } elseif (boolval($request->get('clear_' . $field))) {
                $connection->setSecret($field, null);
            }
        }
        $connection->enabled = boolval($request->get('enabled'));
        $connection->created_user_id = $connection->created_user_id ?? static::userId();
        $connection->updated_user_id = static::userId();
        $connection->save();
        admin_toastr(trans('admin.save_succeeded'));
        return redirect(admin_url('sync'));
    }

    /** The key of the OAuth state in the session. */
    public const OAUTH_SESSION = 'exment_sync_oauth';

    /** what the OAuth flow keeps in the settings of a connection (shown); the tokens are secrets */
    public const OAUTH_SETTINGS = ['oauth_connected_at', 'oauth_scopes'];

    /**
     * The settings without what must not be there: an "oauth_" key the flow did not write, a key that
     * is a token or a secret (a connector that put one there by mistake: it is not kept in clear).
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function cleanSettings(array $settings): array
    {
        return array_filter($settings, function ($key) {
            $key = strtolower(strval($key));
            if (str_starts_with($key, 'oauth_') && !in_array($key, static::OAUTH_SETTINGS, true)) {
                return false;
            }
            return !in_array($key, ['access_token', 'refresh_token', 'id_token', 'token', 'client_secret', 'code_verifier'], true);
        }, ARRAY_FILTER_USE_KEY);
    }

    /** a code_verifier of PKCE (43 to 128 characters of [A-Za-z0-9-._~]) */
    public static function pkceVerifier(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    }

    /** the code_challenge (S256) of a verifier */
    public static function pkceChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /** How long a state is good for (seconds). */
    public const OAUTH_STATE_SECONDS = 600;

    /**
     * The address a service comes back to after the person allowed the app, for a connector:
     * {site}/sync/oauth/callback/{key} (with the admin prefix of the site). The person registers
     * it in the app of the service; the screen of the connection shows it.
     */
    public static function oauthCallbackUrl(string $connectorKey): string
    {
        return admin_urls('sync', 'oauth', 'callback', $connectorKey);
    }

    /**
     * To the service, to allow the app: a random state kept in the session (with the connection,
     * the connector and the time), checked when the service comes back.
     */
    public function oauthStart(Request $request, string $id): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        /** @var SyncConnection $connection */
        $connection = SyncConnection::query()->findOrFail($id);
        $connector = $connection->connectorInstance();
        if (!$connector instanceof SyncOAuth) {
            abort(404);
        }
        $offered = $connector->oauthScopes($connection);
        $chosen = array_values(array_filter((array) $request->get('scopes', []), fn ($s) => is_string($s) && array_key_exists($s, $offered)));
        if ($offered !== [] && $chosen === []) {
            $chosen = [strval(array_key_first($offered))];
        }
        $state = bin2hex(random_bytes(20));
        // PKCE, for a connector that takes it: the verifier in the session, its challenge in the address
        $verifier = $connector instanceof SyncOAuthPkce ? static::pkceVerifier() : null;
        $request->session()->put(static::OAUTH_SESSION, [
            'state' => $state,
            'connection' => intval($connection->id),
            'connector' => $connector->key(),
            'scopes' => $chosen,
            'at' => time(),
            'verifier' => $verifier,
        ]);
        $url = $connector->oauthAuthorizeUrl($connection, static::oauthCallbackUrl($connector->key()), $state, $chosen);
        if (isset($verifier)) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query(['code_challenge' => static::pkceChallenge($verifier), 'code_challenge_method' => 'S256']);
        }
        return redirect()->away($url);
    }

    /**
     * Back from the service: the state checked (the same, for this connector, not older than
     * OAUTH_STATE_SECONDS, used once), the code exchanged for the tokens, kept encrypted.
     */
    public function oauthCallback(Request $request, string $connector): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        $kept = $request->session()->pull(static::OAUTH_SESSION);
        $state = strval($request->query('state', ''));
        $valid = is_array($kept) && is_string($kept['state'] ?? null) && $state !== '' && hash_equals($kept['state'], $state)
            && ($kept['connector'] ?? null) === $connector && time() - intval($kept['at'] ?? 0) <= static::OAUTH_STATE_SECONDS;
        if (!$valid) {
            admin_toastr(exmtrans('sync.oauth.bad_state'), 'error');
            return redirect()->to(admin_url('sync'));
        }
        /** @var SyncConnection|null $connection */
        $connection = SyncConnection::query()->find(intval($kept['connection']));
        $instance = isset($connection) ? $connection->connectorInstance() : null;
        if (!isset($connection) || !$instance instanceof SyncOAuth || $instance->key() !== $connector) {
            admin_toastr(exmtrans('sync.oauth.bad_state'), 'error');
            return redirect()->to(admin_url('sync'));
        }
        $back = admin_urls('sync', 'connections', $connection->id, 'edit');
        if ($request->query('error') !== null) {
            admin_toastr(exmtrans('sync.oauth.denied', ['error' => mb_substr(strval($request->query('error')), 0, 100)]), 'error');
            return redirect()->to($back);
        }
        $code = strval($request->query('code', ''));
        if ($code === '') {
            admin_toastr(exmtrans('sync.oauth.bad_state'), 'error');
            return redirect()->to($back);
        }
        try {
            $verifier = $kept['verifier'] ?? null;
            $error = $instance instanceof SyncOAuthPkce && is_string($verifier)
                ? $instance->oauthExchangePkce($connection, $code, static::oauthCallbackUrl($connector), $verifier)
                : $instance->oauthExchange($connection, $code, static::oauthCallbackUrl($connector));
        } catch (\Throwable $e) {
            // the message of a connector has no secret; anything else: its class only
            \Log::warning('[Exment] the data sync could not connect ' . $connector . ': ' . get_class($e));
            $error = strval(exmtrans('sync.oauth.failed_unknown'));
        }
        if (isset($error)) {
            admin_toastr(exmtrans('sync.oauth.failed', ['message' => $error]), 'error');
            return redirect()->to($back);
        }
        // never a token in the settings (in clear): only what the flow keeps there
        $settings = static::cleanSettings((array) $connection->settings);
        $settings['oauth_connected_at'] = Carbon::now()->toDateTimeString();
        $settings['oauth_scopes'] = implode(' ', (array) ($kept['scopes'] ?? []));
        $connection->settings = $settings;
        $connection->updated_user_id = static::userId();
        $connection->save();
        admin_toastr(exmtrans('sync.oauth.connected'));
        return redirect()->to($back);
    }

    /**
     * What a person decided for the items of a mapping waiting for them (SyncReview): a candidate,
     * a new record, or later. A decision makes the mapping read again from the start (the items of
     * the same values are passed by the engine), so the next run writes them.
     */
    public function saveReviews(Request $request, string $id): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        /** @var SyncMapping $mapping */
        $mapping = SyncMapping::query()->findOrFail($id);
        $decided = 0;
        foreach ((array) $request->get('decision', []) as $reviewId => $choice) {
            $choice = strval($choice);
            if ($choice === '' || $choice === 'later') {
                continue;
            }
            /** @var SyncReview|null $review */
            $review = SyncReview::query()->where('sync_mapping_id', $mapping->id)->whereNull('resolved_at')->find(intval($reviewId));
            if (!isset($review) || !$review->allows($choice)) {
                continue;
            }
            $review->decision = $choice;
            $review->decided_user_id = static::userId();
            $review->decided_at = Carbon::now();
            $review->save();
            $decided++;
        }
        if ($decided > 0) {
            $mapping->cursor = null;
            $mapping->save();
        }
        admin_toastr(exmtrans('sync.review.saved', ['count' => $decided]));
        return redirect()->to(admin_urls('sync', 'mappings', $mapping->id, 'edit'));
    }

    /**
     * The export of a record (SyncExport): GET tries it (nothing is sent) and shows what would be
     * sent; POST sends it.
     */
    public function export(Request $request, Content $content, string $id, string $record): Content|\Illuminate\Http\RedirectResponse
    {
        static::guard();
        /** @var SyncMapping $mapping */
        $mapping = SyncMapping::query()->findOrFail($id);
        $table = $mapping->customTable();
        $value = isset($table) ? $table->getValueModel()->query()->find(intval($record)) : null;
        if (!$value instanceof \Exceedone\Exment\Model\CustomValue) {
            abort(404);
        }
        $back = admin_urls('data', $table->table_name, $value->id);
        $send = $request->isMethod('post');
        try {
            $result = \Exceedone\Exment\Services\Sync\SyncExport::run($mapping, $value, !$send, static::userId());
            $error = null;
        } catch (\Exceedone\Exment\Services\Sync\SyncException $e) {
            $result = null;
            $error = $e->getMessage();
        }
        if ($send) {
            if (isset($error)) {
                admin_toastr($error, 'error');
            } else {
                admin_toastr(exmtrans('sync.export.done.' . $result->kind));
            }
            return redirect()->to($back);
        }
        $this->AdminContent($content);
        $content->row(view('exment::sync.export', [
            'mapping' => $mapping,
            'record' => $value,
            'result' => $result,
            'error' => $error,
            'link' => \Exceedone\Exment\Services\Sync\SyncExport::link($mapping, $value),
            'back' => $back,
        ]));
        return $content;
    }

    public function testConnection(string $id): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        /** @var SyncConnection $connection */
        $connection = SyncConnection::query()->findOrFail($id);
        $connector = $connection->connectorInstance();
        $error = isset($connector) ? $connector->test($connection) : strval(exmtrans('sync.message.not_ready'));
        if (isset($error)) {
            admin_toastr(admin_html_message(exmtrans('sync.message.test_failed', ['message' => esc_html($error)])), 'error');
        } else {
            admin_toastr(exmtrans('sync.message.test_succeeded'));
        }
        return redirect(admin_url('sync'));
    }

    public function mapping(Request $request, Content $content, ?string $id = null): Content
    {
        static::guard();
        $this->AdminContent($content);
        $mapping = isset($id) ? SyncMapping::query()->findOrFail($id) : new SyncMapping([
            'sync_connection_id' => intval($request->get('connection')),
            'interval_minutes' => 30,
            'conflict_rule' => SyncMapping::CONFLICT_REMOTE,
            'delete_rule' => SyncMapping::DELETE_MARK,
        ]);
        /** @var SyncConnection $connection */
        $connection = SyncConnection::query()->findOrFail($mapping->sync_connection_id);
        $connector = $connection->connectorInstance();
        if (!isset($connector)) {
            abort(404);
        }
        $objects = [];
        $fields = [];
        $error = null;
        try {
            $objects = $connector->objects($connection);
            $object = strval($request->get('remote_object', $mapping->remote_object));
            if ($object !== '') {
                $fields = $connector->fields($connection, $object);
            }
        } catch (\Throwable $e) {
            $error = $e instanceof \Exceedone\Exment\Services\Sync\SyncException ? $e->getMessage() : get_class($e);
        }
        $table = CustomTable::getEloquent(intval($request->get('custom_table_id', $mapping->custom_table_id)));
        $connectorFields = [];
        if ($connector instanceof \Exceedone\Exment\Services\Sync\SyncMappingFields && strval($request->get('remote_object', $mapping->remote_object)) !== '') {
            try {
                $connectorFields = $connector->mappingFields($connection, strval($request->get('remote_object', $mapping->remote_object)), $mapping);
            } catch (\Throwable $e) {
                $error = $error ?? ($e instanceof \Exceedone\Exment\Services\Sync\SyncException ? $e->getMessage() : get_class($e));
            }
        }
        $content->row(view('exment::sync.mapping', [
            'connectorFields' => $connectorFields,
            'writesItself' => $connector instanceof \Exceedone\Exment\Services\Sync\SyncWriter,
            'mapping' => $mapping,
            'connection' => $connection,
            'objects' => $objects,
            'fields' => $fields,
            'error' => $error,
            'tables' => static::tables(),
            'table' => $table,
            'columns' => isset($table) ? $table->custom_columns_cache->pluck('column_view_name', 'column_name')->all() : [],
            'suggested' => isset($table) ? static::suggest($fields, $table) : [],
            'remoteObject' => strval($request->get('remote_object', $mapping->remote_object)),
            'reviews' => $mapping->exists ? SyncReview::waiting(intval($mapping->id)) : collect(),
        ]));
        return $content;
    }

    public function saveMapping(Request $request, ?string $id = null): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        $mapping = isset($id) ? SyncMapping::query()->findOrFail($id) : new SyncMapping(['sync_connection_id' => intval($request->get('sync_connection_id'))]);
        /** @var SyncConnection $connection */
        $connection = SyncConnection::query()->findOrFail($mapping->sync_connection_id);
        $table = CustomTable::getEloquent(intval($request->get('custom_table_id')));
        $object = trim(strval($request->get('remote_object')));
        if (!isset($table) || $object === '' || trim(strval($request->get('name'))) === '') {
            admin_toastr(exmtrans('sync.message.mapping_required'), 'error');
            return back()->withInput();
        }
        // the settings of the connector on the mapping
        $connectorValues = [];
        $connector = $connection->connectorInstance();
        if ($connector instanceof \Exceedone\Exment\Services\Sync\SyncMappingFields) {
            foreach (array_keys($connector->mappingFields($connection, $object, $mapping)) as $field) {
                $connectorValues[$field] = mb_substr(trim(strval($request->get('connector_' . $field))), 0, 1000);
            }
            $error = $connector->checkMappingFields($connection, $object, $connectorValues);
            if (isset($error)) {
                admin_toastr($error, 'error');
                return back()->withInput();
            }
        }
        $map = [];
        foreach ((array)$request->get('field_map', []) as $remote => $column) {
            if (!is_nullorempty($column) && !is_nullorempty($remote)) {
                $map[] = ['remote' => strval($remote), 'column' => strval($column)];
            }
        }
        $mapping->fill([
            'name' => mb_substr(trim(strval($request->get('name'))), 0, 100),
            'remote_object' => $object,
            'remote_label' => mb_substr(strval($request->get('remote_label')), 0, 255),
            'custom_table_id' => $table->id,
            'direction' => SyncMapping::DIRECTION_IMPORT,
            'interval_minutes' => in_array(intval($request->get('interval_minutes')), SyncMapping::INTERVALS, true) ? intval($request->get('interval_minutes')) : 30,
            'conflict_rule' => in_array($request->get('conflict_rule'), SyncMapping::CONFLICT_RULES, true) ? $request->get('conflict_rule') : SyncMapping::CONFLICT_REMOTE,
            'delete_rule' => in_array($request->get('delete_rule'), SyncMapping::DELETE_RULES, true) ? $request->get('delete_rule') : SyncMapping::DELETE_MARK,
            'field_map' => $map,
            'options' => [
                'keep_times' => boolval($request->get('keep_times')),
                'check_deletes' => boolval($request->get('check_deletes')),
                'connector' => $connectorValues,
            ],
            'enabled' => boolval($request->get('enabled')),
        ]);
        $mapping->save();
        admin_toastr(trans('admin.save_succeeded'));
        return redirect(admin_url('sync'));
    }

    public function run(Request $request, string $id): \Illuminate\Http\RedirectResponse
    {
        static::guard();
        /** @var SyncMapping $mapping */
        $mapping = SyncMapping::query()->findOrFail($id);
        $dry = boolval($request->get('dry'));
        if (!$dry && SyncRun::query()->where('sync_mapping_id', $mapping->id)->where('status', SyncRun::STATUS_RUNNING)->exists()) {
            admin_toastr(exmtrans('sync.message.already_running'), 'error');
            return redirect(admin_url('sync'));
        }
        $run = SyncEngine::start($mapping, $dry, 'manual', static::userId());
        return redirect()->to(strval(admin_urls('sync', 'runs', $run->id)));
    }

    public function showRun(Content $content, string $id): Content
    {
        static::guard();
        $this->AdminContent($content);
        /** @var SyncRun $run */
        $run = SyncRun::query()->findOrFail($id);
        $content->row(view('exment::sync.run', [
            'run' => $run,
            'mapping' => SyncMapping::query()->find($run->sync_mapping_id),
            'runErrors' => $run->errors()->orderBy('id')->limit(500)->get(),
        ]));
        return $content;
    }

    /**
     * The old URL and the new one of each item (the table of a move).
     */
    public function links(string $id): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        static::guard();
        /** @var SyncMapping $mapping */
        $mapping = SyncMapping::query()->findOrFail($id);
        $table = $mapping->customTable();
        return response()->streamDownload(function () use ($mapping, $table) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, ['remote_id', 'remote_url', 'exment_id', 'exment_url', 'remote_deleted_at'], escape: '\\');
            SyncLink::query()->where('sync_mapping_id', $mapping->id)->orderBy('id')->chunk(1000, function ($links) use ($out, $table) {
                foreach ($links as $link) {
                    /** @var SyncLink $link */
                    fputcsv($out, array_map(fn ($v) => AuditReportController::csvCell(strval($v)), [
                        $link->remote_id,
                        $link->remote_url,
                        $link->custom_value_id,
                        isset($table, $link->custom_value_id) ? admin_urls('data', $table->table_name, $link->custom_value_id) : '',
                        optional($link->remote_deleted_at)->format('Y-m-d H:i:s'),
                    ]), escape: '\\');
                }
            });
            fclose($out);
        }, 'sync-links-' . $mapping->id . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * The column of each field: one of the same name or label.
     *
     * @param array<int, RemoteField> $fields
     * @return array<string, string> field code => column name
     */
    public static function suggest(array $fields, CustomTable $table): array
    {
        $suggested = [];
        foreach ($fields as $field) {
            foreach ($table->custom_columns_cache as $column) {
                if (in_array(mb_strtolower($field->code), [mb_strtolower($column->column_name), mb_strtolower($column->column_view_name)], true)
                    || mb_strtolower($field->label) === mb_strtolower($column->column_view_name)) {
                    $suggested[$field->code] = $column->column_name;
                    break;
                }
            }
        }
        return $suggested;
    }

    /**
     * @return array<int|string, string>
     */
    protected static function tables(): array
    {
        return CustomTable::query()->orderBy('order')->orderBy('id')->get()->pluck('table_view_name', 'id')->all();
    }

    protected static function userId(): ?int
    {
        $id = \Exment::getUserId();
        return is_null($id) ? null : intval($id);
    }

    /**
     * The system administrators only, while the feature is used.
     */
    protected static function guard(): void
    {
        $user = \Exment::user();
        if (!isset($user) || !$user->isAdministrator() || !SyncEngine::enabled()) {
            abort(403);
        }
    }
}
