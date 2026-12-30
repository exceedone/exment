<?php

namespace Exceedone\Exment\Model;

use Illuminate\Support\Facades\Config;
use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Model\File as ExmentFile;
use Carbon\Carbon;
use Storage;
use Cache;

/**
 * System definition.
 *
 * @property mixed $system_value
 * @method static boolean|void initialized($arg = null)
 * @method static string|void site_name($arg = null)
 * @method static boolean|void meili_file_text($arg = null)
 * @method static int|void automation_run_days($arg = null)
 * @method static mixed automation_webhooks($arg = null)
 * @method static string|void site_name_short($arg = null)
 * @method static string|void site_logo($arg = null)
 * @method static string|void site_logo_mini($arg = null)
 * @method static string|void site_favicon($arg = null)
 * @method static string|void site_skin($arg = null)
 * @method static string|void site_layout($arg = null)
 * @method static string|void ui_design($arg = null)
 * @method static boolean|void api_available($arg = null)
 * @method static int|null|void api_max_rate_limit($arg = null)
 * @method static int|null|void login_max_attempts($arg = null)
 * @method static int|null|void login_decay_minutes($arg = null)
 * @method static int|null|void api_site_rate_limit($arg = null)
 * @method static int|null|void api_write_rate_limit($arg = null)
 * @method static mixed api_rate_fixed($arg = null)
 * @method static string|null|void site_theme($arg = null)
 * @method static boolean|void outside_api($arg = null)
 * @method static int|string|void update_notice_days($arg = null)
 * @method static boolean|void permission_available($arg = null)
 * @method static boolean|void organization_available($arg = null)
 * @method static boolean|void logging_toggle_available($arg = null)
 * @method static int|void logging_slow_request_seconds($arg = null)
 * @method static int|void logging_slow_sql_seconds($arg = null)
 * @method static int|void logging_max_per_hour($arg = null)
 * @method static string|void filter_search_type($arg = null)
 * @method static string|void system_mail_host($arg = null)
 * @method static string|void system_mail_port($arg = null)
 * @method static string|void system_mail_username($arg = null)
 * @method static string|void system_mail_password($arg = null)
 * @method static string|void system_mail_encryption($arg = null)
 * @method static string|void system_mail_from($arg = null)
 * @method static string|void system_mail_body_type($arg = null)
 * @method static string|void system_mail_from_view_name($arg = null)
 * @method static string|void system_mail_auth($arg = null)
 * @method static string|void system_mail_oauth_tenant($arg = null)
 * @method static string|void system_mail_oauth_client_id($arg = null)
 * @method static string|void system_mail_oauth_client_secret($arg = null)
 * @method static string|void system_mail_oauth_refresh_token($arg = null)
 * @method static string|void system_mail_oauth_connected_at($arg = null)
 * @method static boolean|void userview_available($arg = null)
 * @method static boolean|void userdashboard_available($arg = null)
 * @method static boolean|void dashboard_guide_admin_only($arg = null)
 * @method static string|void default_date_format($arg = null)
 * @method static int|void grid_pager_count($arg = null)
 * @method static int|void datalist_pager_count($arg = null)
 * @method static bool|void data_optimistic_lock($arg = null)
 * @method static string|null|void storage_new_table_mode($arg = null)
 * @method static string|null|void storage_defaults_applied($arg = null)
 * @method static bool|void storage_new_table_notice($arg = null)
 * @method static string|void grid_default_order($arg = null)
 * @method static mixed db_maintenance_plan($arg = null)
 * @method static mixed db_maintenance_log($arg = null)
 * @method static string|null|void menu_open($arg = null)
 * @method static array<mixed>|void grid_filter_disable_flg($arg = null)
 * @method static string|void system_values_pos($arg = null)
 * @method static string|void data_submit_redirect($arg = null)
 * @method static array<mixed>|void header_user_info($arg = null)
 * @method static array<int, string>|void allowed_locales($arg = null)
 * @method static bool|void locale_from_browser($arg = null)
 * @method static bool|void grid_inline_edit_available($arg = null)
 * @method static boolean|void complex_password($arg = null)
 * @method static int|void password_expiration_days($arg = null)
 * @method static boolean|void first_change_password($arg = null)
 * @method static int|void password_history_cnt($arg = null)
 * @method static bool|void login_notify_new_ip($arg = null)
 * @method static bool|void login_notify_new_ip_mail($arg = null)
 * @method static string|void login_background_color($arg = null)
 * @method static string|void login_page_image($arg = null)
 * @method static string|void login_page_image_type($arg = null)
 * @method static string|void web_ip_filters($arg = null)
 * @method static string|void api_ip_filters($arg = null)
 * @method static mixed web_ip_filter_exempt_users($arg = null)
 * @method static mixed web_ip_filter_exempt_organizations($arg = null)
 * @method static mixed web_ip_filter_exempt_role_groups($arg = null)
 * @method static mixed api_allowed_users($arg = null)
 * @method static mixed api_allowed_organizations($arg = null)
 * @method static mixed api_allowed_role_groups($arg = null)
 * @method static int|void org_joined_type_role_group($arg = null)
 * @method static int|void org_joined_type_custom_value($arg = null)
 * @method static int|void filter_multi_user($arg = null)
 * @method static int|void custom_value_save_autoshare($arg = null)
 * @method static boolean|void backup_enable_automatic($arg = null)
 * @method static int|void backup_automatic_term($arg = null)
 * @method static int|void backup_automatic_hour($arg = null)
 * @method static array<mixed>|void backup_target($arg = null)
 * @method static Carbon|void backup_automatic_executed($arg = null)
 * @method static int|void backup_history_files($arg = null)
 * @method static bool|void backup_history_include_manual($arg = null)
 * @method static boolean|void operation_log_enable_automatic($arg = null)
 * @method static int|void operation_log_keep_days($arg = null)
 * @method static string|void operation_log_automatic_week($arg = null)
 * @method static string|void operation_log_automatic_month($arg = null)
 * @method static string|void operation_log_automatic_day($arg = null)
 * @method static string|void operation_log_automatic_hour($arg = null)
 * @method static string|void operation_log_automatic_minute($arg = null)
 * @method static Carbon|void operation_log_automatic_executed($arg = null)
 * @method static int|null|void log_retention_login_log($arg = null)
 * @method static int|null|void log_retention_permission_change($arg = null)
 * @method static string|null|void audit_report_schedule($arg = null)
 * @method static bool|null|void audit_report_mail($arg = null)
 * @method static int|null|void log_retention_app_log($arg = null)
 * @method static string|null|void log_app_level($arg = null)
 * @method static bool|void log_app_daily($arg = null)
 * @method static string|null|void operation_log_scope($arg = null)
 * @method static bool|void log_archive_enabled($arg = null)
 * @method static string|null|void log_archive_driver($arg = null)
 * @method static int|null|void log_archive_years($arg = null)
 * @method static bool|void log_store_input($arg = null)
 * @method static string|null|void log_ip_mode($arg = null)
 * @method static mixed log_alerts($arg = null)
 * @method static mixed log_alerts_until($arg = null)
 * @method static mixed log_chain_heads($arg = null)
 * @method static mixed log_chain_verified($arg = null)
 * @method static mixed log_chain_pass($arg = null)
 * @method static mixed country_filter($arg = null)
 * @method static mixed country_filter_failures($arg = null)
 * @method static mixed country_filter_htaccess($arg = null)
 * @method static mixed country_filter_told($arg = null)
 * @method static mixed country_filter_checks($arg = null)
 * @method static mixed country_filter_seen($arg = null)
 * @method static mixed app_key_migrate($arg = null)
 * @method static mixed secret_ages($arg = null)
 * @method static mixed ai_masking($arg = null)
 * @method static mixed ai_guard($arg = null)
 * @method static bool|void log_archive_encrypt($arg = null)
 * @method static bool|void mail_log_no_body($arg = null)
 * @method static bool|void browser_log_pages($arg = null)
 * @method static int|null|void log_retention_browser_log($arg = null)
 * @method static int|null|void log_retention_mcp_log($arg = null)
 * @method static int|null|void log_retention_data_access($arg = null)
 * @method static int|null|void log_retention_data_access_daily($arg = null)
 * @method static int|null|void log_retention_log_alerts($arg = null)
 * @method static int|null|void log_retention_performance_log($arg = null)
 * @method static string|null|void data_access_summarized_until($arg = null)
 * @method static bool|void log_privacy_notice_shown($arg = null)
 * @method static string|null|void encrypted_values_position($arg = null)
 * @method static boolean|void login_use_2factor($arg = null)
 * @method static string|void login_2factor_provider($arg = null)
 * @method static int|null|void login_2factor_valid_period($arg = null)
 * @method static int|null|void login_2factor_grace_days($arg = null)
 * @method static int|null|void login_2factor_remember_days($arg = null)
 * @method static \Carbon\Carbon|null|void login_2factor_started_at($arg = null)
 * @method static array<mixed>|void system_admin_users($arg = null)
 * @method static boolean|void show_default_login_provider($arg = null)
 * @method static boolean|void sso_redirect_force($arg = null)
 * @method static boolean|void sso_jit($arg = null)
 * @method static string|void sso_accept_mail_domain($arg = null)
 * @method static array<mixed>|void jit_rolegroups($arg = null)
 * @method static string|void system_slack_user_column($arg = null)
 * @method static string|void system_line_channel_token($arg = null)
 * @method static string|void system_line_channel_secret($arg = null)
 * @method static string|void system_teams_workflow_url($arg = null)
 * @method static string|void system_lineworks_client_id($arg = null)
 * @method static string|void system_lineworks_client_secret($arg = null)
 * @method static string|void system_lineworks_service_account($arg = null)
 * @method static string|void system_lineworks_private_key($arg = null)
 * @method static string|void system_lineworks_bot_id($arg = null)
 * @method static string|void lookup_postal_source($arg = null)
 * @method static boolean|void lookup_postal_auto_update($arg = null)
 * @method static boolean|void lookup_postal_office($arg = null)
 * @method static string|void lookup_japanpost_client_id($arg = null)
 * @method static string|void lookup_japanpost_forwarded_for($arg = null)
 * @method static string|void lookup_japanpost_secret_key($arg = null)
 * @method static string|void lookup_nta_app_id($arg = null)
 * @method static int|void lookup_postal_import_id($arg = null)
 * @method static string|void lookup_postal_imported_at($arg = null)
 * @method static int|void lookup_postal_rows($arg = null)
 * @method static string|void lookup_postal_sha256($arg = null)
 * @method static string|void lookup_postal_last_error($arg = null)
 * @method static string|void system_lineworks_user_column($arg = null)
 * @method static string|void system_chatwork_api_token($arg = null)
 * @method static string|void system_chatwork_user_column($arg = null)
 * @method static string|void ai_agent_anthropic_api_key($arg = null)
 * @method static string|void ai_openai_api_key($arg = null)
 * @method static string|void ai_gemini_api_key($arg = null)
 * @method static mixed ai_providers($arg = null)
 * @method static string|void byo_ai_ocr_model($arg = null)
 * @method static string|void byo_ai_chat_model($arg = null)
 * @method static string|void system_line_oa_basic_id($arg = null)
 * @method static boolean|void safety_check_auto_enabled($arg = null)
 * @method static int|void safety_check_min_scale($arg = null)
 * @method static int|void safety_check_cooldown_minutes($arg = null)
 * @method static int|void safety_check_comment_window_minutes($arg = null)
 * @method static int|void safety_check_max_bulletin_age_minutes($arg = null)
 * @method static int|void safety_check_resend_throttle_minutes($arg = null)
 * @method static int|void safety_check_answer_url_expire_days($arg = null)
 * @method static array<int, string>|void safety_check_target_organizations($arg = null)
 * @method static int|null|void safety_check_target_view($arg = null)
 * @method static array<int, string>|void safety_check_excluded_users($arg = null)
 * @method static Carbon|void safety_check_last_feed_time($arg = null)
 * @method static string|null|void comment_markdown_start($arg = null)
 * @method static bool|void publicform_available($arg = null)
 * @method static mixed features($arg = null)
 * @method static bool|void queue_by_cron($arg = null)
 * @method static mixed site_theme($arg = null)
 * @method static mixed guest_policy($arg = null)
 * @method static mixed account_inactivity($arg = null)
 * @method static string|null|void account_inactivity_since($arg = null)
 * @method static string|null|void account_inactivity_ran($arg = null)
 * @method static mixed access_review($arg = null)
 * @method static mixed version_thinning($arg = null)
 * @method static mixed version_thinning_log($arg = null)
 * @method static mixed version_thinning_stats($arg = null)
 * @method static mixed version_thinning_monthly($arg = null)
 * @method static mixed data_archive_policies($arg = null)
 * @method static string|null|void data_archive_driver($arg = null)
 * @method static mixed menu_arrange_backup($arg = null)
 * @method static mixed maintenance($arg = null)
 * @method static mixed maintenance_missed_schedule($arg = null)
 * @method static string|null|void site_id($arg = null)
 * @method static mixed admin_notices_sent($arg = null)
 * @method static mixed storage_late_rows($arg = null)
 * @method static mixed scheduled_job_alerted($arg = null)
 * @method static mixed tuning_data_stats($arg = null)
 * @method static mixed tuning_index_pending($arg = null)
 * @method static string|void recaptcha_site_key($arg = null)
 * @method static string|void recaptcha_secret_key($arg = null)
 * @method static string|void recaptcha_type($arg = null)
 * @method static string|void meili_host($arg = null)
 * @method static string|void meili_key($arg = null)
 * @method static string|void meili_index($arg = null)
 * @method static boolean|void meili_global_search($arg = null)
 * @method static boolean|void meili_realtime_sync($arg = null)
 * @method static int|void meili_batch_size($arg = null)
 * @method static boolean|void meili_repair_enabled($arg = null)
 * @method static string|void meili_repair_at($arg = null)
 * @method static string|void meili_filter_mode($arg = null)
 * @method static array<string, mixed>|void meili_indexed_at($arg = null)
 * @method static string|null|void file_server_meili_index($arg = null)
 * @method static array<string, mixed>|string|null|void site_theme_settings($arg = null)
 * @method static mixed ai_policy_consents($arg = null)
 * @method static string|null|void data_key_backup_at($arg = null)
 * @method static array<string, mixed>|null|void data_key_backup_confirmed($arg = null)
 * @method static array<int, string>|null|void data_key_backup_ids($arg = null)
 * @method static array<string, mixed>|null|void data_key_check($arg = null)
 * @phpstan-consistent-constructor
 */
class System extends ModelBase
{
    use Traits\UseRequestSessionTrait;
    use Traits\ClearCacheTrait;

    protected $casts = ['role' => 'json'];
    protected $primaryKey = 'system_name';
    public $incrementing = false;

    // @phpstan-ignore-next-line
    protected static $requestSession = [];

    /**
     * Event dispatchers that already reset the request lookup indexes at queue-job boundaries.
     *
     * @var \WeakMap<object, bool>|null
     */
    protected static $requestIndexJobListeners = null;

    /**
     * Request lookup indexes and missing-id memos (UseRequestSessionTrait) must not outlive a
     * queue-worker job: the static request session itself survives between jobs. Jobs on the
     * "sync" connection run inside the current request and keep them.
     */
    public static function listenRequestIndexJobBoundary(): void
    {
        if (!function_exists('app') || !app()->bound('events')) {
            return;
        }
        $events = app('events');
        static::$requestIndexJobListeners ??= new \WeakMap();
        if (isset(static::$requestIndexJobListeners[$events])) {
            return;
        }
        static::$requestIndexJobListeners[$events] = true;
        $events->listen(\Illuminate\Queue\Events\JobProcessing::class, function ($event) {
            if ($event->connectionName !== 'sync') {
                static::clearRequestIndexes();
            }
        });
    }

    /**
     * Drop every request lookup index / missing-id memo.
     */
    public static function clearRequestIndexes(): void
    {
        static::clearRequestSessionPrefix((string)strstr(Define::SYSTEM_KEY_SESSION_ALL_RECORDS, '%s', true));
    }

    /**
     * Drop the request memory entries whose key starts with $prefix.
     */
    public static function clearRequestSessionPrefix(string $prefix): void
    {
        foreach (array_keys(static::$requestSession) as $key) {
            if (is_string($key) && str_starts_with($key, $prefix)) {
                unset(static::$requestSession[$key]);
            }
        }
    }

    /**
     * Key of the identity of the user the cached custom value models were read for.
     */
    protected const MODEL_CACHE_USER_KEY = 'exment_model_cache_user';

    /**
     * The cached custom value models (and the "not found" answers) were read through the permission scope of
     * one user. Drop them as soon as another user, or none, is authenticated, so that they are never served
     * to someone else. Must run before every read or write of Define::SYSTEM_KEY_SESSION_CUSTOM_VALUE_VALUE.
     */
    public static function syncModelCacheUser(): void
    {
        $user = \Exment::user();
        $identity = is_null($user) ? '' : get_class($user) . ':' . $user->getAuthIdentifier();

        if (array_key_exists(static::MODEL_CACHE_USER_KEY, static::$requestSession)
            && static::$requestSession[static::MODEL_CACHE_USER_KEY] === $identity) {
            return;
        }

        static::clearRequestSessionPrefix((string)strstr(Define::SYSTEM_KEY_SESSION_CUSTOM_VALUE_VALUE, '%s', true));
        static::$requestSession[static::MODEL_CACHE_USER_KEY] = $identity;
    }


    // @phpstan-ignore-next-line
    public static function __callStatic($name, $argments)
    {
        // Get system setting value
        if (static::hasFunction($name)) {
            $setting = \Exceedone\Exment\Services\CoreExtensions::systemSettings()[$name];
            return static::getset_system_value($name, $setting, $argments);
        }

        return parent::__callStatic($name, $argments);
    }

    /**
     * Get request session. This value avaibables only one request.
     *
     * @param string $key key name.
     * @param mixed $value setting value.
     * @return mixed|null
     */
    public static function requestSession($key, $value = null)
    {
        if (is_null($value)) {
            // check array_has
            if (array_has(static::$requestSession, $key)) {
                return static::$requestSession[$key];
            }

            return null;
        } elseif ($value instanceof \Closure) {
            // check array_has
            if (array_has(static::$requestSession, $key)) {
                return static::$requestSession[$key];
            }

            $val = $value();
            static::setRequestSession($key, $val);
            return $val;
        }
        static::setRequestSession($key, $value);
        return null;
    }

    /**
     * Set Request Session.
     *
     * @param string $key
     * @param mixed $value
     * @return void
     */
    public static function setRequestSession($key, $value)
    {
        static::$requestSession[$key] = $value;
    }

    /**
     * Has Request Settion.
     *
     * @param string $key
     * @return bool
     */
    public static function hasRequestSession($key)
    {
        return array_has(static::$requestSession, $key);
    }

    /**
     * clear all request settion
     */

    // @phpstan-ignore-next-line
    public static function clearRequestSession($key = null)
    {
        if (!isset($key)) {
            static::$requestSession = [];
            \Exceedone\Exment\Services\Storage\TableStorage::forgetSeen();
        } else {
            array_forget(static::$requestSession, $key);
            // the rows a collection of all the records was made from (LazyRecords)
            foreach ((array)$key as $k) {
                unset(static::$requestSession[$k . static::LAZY_RECORDS_SUFFIX]);
            }
        }
    }

    /**
     * All request session entries, to put back after a block whose own cache
     * entries must not outlive it.
     *
     * @return array<string,mixed>
     */
    public static function getRequestSessionAll(): array
    {
        return static::$requestSession;
    }

    /**
     * @param array<string,mixed> $entries
     */
    public static function setRequestSessionAll(array $entries): void
    {
        static::$requestSession = $entries;
    }

    /**
     * Get Request Settion key already setted.
     *
     * @return \Illuminate\Support\Collection
     */

    // @phpstan-ignore-next-line
    public static function getRequestSessionKeys(): \Illuminate\Support\Collection
    {
        $result = collect();
        foreach (static::$requestSession as $key => $value) {
            $result->push($key);
        }
        return $result;
    }

    /**
     * Get and set from cache.
     *
     * @param string $key key name.
     * @param mixed $value setting value.
     * @param bool $onlySetTrue if this arg is true, set cache if val is true.
     * @return mixed
     */
    public static function cache($key, $value = null, $onlySetTrue = false)
    {
        if (is_null($value)) {
            // first, check request session (a null kept there too: worked out already in this request)
            if (array_key_exists($key, static::$requestSession)) {
                return static::$requestSession[$key];
            }

            // one read of the store: has() reads the value too, and a null is not kept (ISS00413)
            if (boolval(config('exment.use_cache', false)) && !is_null($val = static::readStore($key))) {
                static::setRequestSession($key, $val);
                return $val;
            }

            return null;
        } elseif ($value instanceof \Closure) {
            // a null is kept for the request too: a setting that has no value was read from the
            // store (and worked out) again on every call
            if (array_key_exists($key, static::$requestSession)) {
                return static::$requestSession[$key];
            }

            // the key in the store under the generation read now, before the value is worked out:
            // the value is kept under that key. Kept under the key of a generation read after it
            // (the cache cleared meanwhile on this server or another), a value read from the
            // database before the clear would be read as new until the next clear.
            $useCache = boolval(config('exment.use_cache', false));
            $storeKey = $useCache ? static::storeKey($key) : null;

            // one read of the store: has() reads the value too, and a null is not kept (ISS00413)
            if ($useCache && !is_null($val = static::readStore($key, $storeKey))) {
                static::setRequestSession($key, $val);
                return $val;
            }

            // get value
            $val = $value();

            static::setRequestSession($key, $val);

            // if arg $onlySetTrue is true and $val is not true, not set cache
            if ($onlySetTrue && $val !== true) {
                return $val;
            }

            // set cache. Not a null: the store gives null for a key it does not have, so a null kept
            // there would only be written again by every request
            if ($useCache && !is_null($val)) {
                static::writeStore($key, $val, $storeKey);
            }
            return $val;
        }

        static::setRequestSession($key, $value);
        static::writeStore($key, $value);
    }

    /** After the key of all the records of a definition table: its rows (LazyRecords). */
    public const LAZY_RECORDS_SUFFIX = '_lazy';

    /**
     * What the request has of all the records of a definition table: the collection (or null), and its
     * rows (or null). Asked for each record looked up.
     *
     * @param string $key the key of the collection
     * @return array{0: mixed, 1: LazyRecords|null}
     */
    public static function requestRecords(string $key): array
    {
        return [static::$requestSession[$key] ?? null, static::$requestSession[$key . static::LAZY_RECORDS_SUFFIX] ?? null];
    }

    /**
     * The attributes of the models of a collection kept in the store (toCacheValue()), without making
     * the models. Null when the store does not have it, or it is not a collection of models of the class.
     *
     * @param string $key
     * @param string $class
     * @return array{class: class-string, rows: array<int|string, array<string, mixed>>}|null
     */
    public static function cachedModelRows(string $key, string $class): ?array
    {
        $value = static::store()->get(static::storeKey($key));
        if (!is_array($value) || ($value[static::CACHE_MARKER] ?? null) !== 'collection' || !is_array($value['items'] ?? null)) {
            return null;
        }
        $rows = [];
        foreach ($value['items'] as $k => $item) {
            if (!is_array($item) || ($item[static::CACHE_MARKER] ?? null) !== 'model' || ($item['class'] ?? null) !== $class
                || !is_array($item['attributes'] ?? null) || !boolval($item['exists'] ?? true)) {
                return null;
            }
            $rows[$k] = $item['attributes'];
        }
        $collectionClass = strval($value['class'] ?? '');
        if (!is_a($collectionClass, \Illuminate\Support\Collection::class, true)) {
            $collectionClass = \Illuminate\Support\Collection::class;
        }
        return ['class' => $collectionClass, 'rows' => $rows];
    }

    /** A value that the store does not keep (an object other than a model or a collection). */
    protected const NOT_CACHEABLE = "\0exment-not-cacheable";

    /** The marker of a model or a collection kept as an array in the store. */
    public const CACHE_MARKER = '__exment_cache';

    /**
     * A value of the cache as the store reads it: the models and the collections made again from
     * their arrays (toCacheValue()); an object the store could not make (a site whose
     * config/cache.php has serializable_classes => false, Laravel 13's default, and a value kept
     * as an object before) is not used.
     *
     * @param string $key
     * @param string|null $storeKey the key in the store, when it is known already (see cache())
     * @return mixed
     */
    protected static function readStore($key, ?string $storeKey = null)
    {
        $val = static::store()->get($storeKey ?? static::storeKey($key));
        if (is_null($val)) {
            return null;
        }
        $val = static::fromCacheValue($val);
        return static::hasIncompleteObject($val) ? null : $val;
    }

    /**
     * Keep a value in the store, as arrays and scalars only (toCacheValue()). A value with another
     * object is not kept (it is read again on the next request).
     *
     * @param string $key
     * @param mixed $value
     * @param string|null $storeKey the key in the store, when it is known already (see cache())
     */
    protected static function writeStore($key, $value, ?string $storeKey = null): void
    {
        // data read inside an open transaction may be rolled back, and is not what other requests see:
        // it stays in this request only
        if (static::inAnyTransaction()) {
            return;
        }
        $plain = static::toCacheValue($value);
        if ($plain === static::NOT_CACHEABLE) {
            return;
        }
        // never fails the request: with the file store, the folder may have been emptied by another
        // request just then (the cache cleared); tried once more, then left out
        \Exceedone\Exment\Services\PlainCache::put($storeKey ?? static::storeKey($key), $plain, Define::CACHE_CLEAR_MINUTE, static::store());
    }

    /**
     * Whether any database connection has an open transaction (what it holds may be rolled back).
     */
    public static function inAnyTransaction(): bool
    {
        try {
            foreach (\DB::getConnections() as $connection) {
                if ($connection->transactionLevel() > 0) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            // no connection yet
        }
        return false;
    }

    /**
     * A value of the cache as arrays and scalars (ISS00349): Laravel 13's config/cache.php does not
     * let the cache make objects again (serializable_classes => false), so a model is kept as its
     * class and attributes, a collection as its items.
     *
     * @param mixed $value
     * @return mixed the plain value, or NOT_CACHEABLE
     */
    public static function toCacheValue($value)
    {
        if (is_null($value) || is_scalar($value)) {
            return $value;
        }
        if ($value instanceof \Illuminate\Database\Eloquent\Model) {
            return [static::CACHE_MARKER => 'model', 'class' => get_class($value), 'attributes' => $value->getAttributes(), 'exists' => $value->exists];
        }
        if ($value instanceof \Illuminate\Support\Collection) {
            $items = static::toCacheValue($value->all());
            if ($items === static::NOT_CACHEABLE) {
                return static::NOT_CACHEABLE;
            }
            return [static::CACHE_MARKER => 'collection', 'class' => get_class($value), 'items' => $items];
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $k => $item) {
                $plain = static::toCacheValue($item);
                if ($plain === static::NOT_CACHEABLE) {
                    return static::NOT_CACHEABLE;
                }
                $result[$k] = $plain;
            }
            return $result;
        }
        return static::NOT_CACHEABLE;
    }

    /**
     * The value of toCacheValue() made again: the models and the collections.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function fromCacheValue($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        $kind = $value[static::CACHE_MARKER] ?? null;
        if ($kind === 'model') {
            $class = strval($value['class'] ?? '');
            if (!is_subclass_of($class, \Illuminate\Database\Eloquent\Model::class)) {
                return null;
            }
            /** @var \Illuminate\Database\Eloquent\Model $model */
            $model = (new $class())->newFromBuilder((array) ($value['attributes'] ?? []));
            $model->exists = boolval($value['exists'] ?? true);
            return $model;
        }
        if ($kind === 'collection') {
            $class = strval($value['class'] ?? '');
            $items = static::fromCacheValue((array) ($value['items'] ?? []));
            if ($class !== \Illuminate\Support\Collection::class && !is_subclass_of($class, \Illuminate\Support\Collection::class)) {
                $class = \Illuminate\Support\Collection::class;
            }
            return new $class($items);
        }
        $result = [];
        foreach ($value as $k => $item) {
            $result[$k] = static::fromCacheValue($item);
        }
        return $result;
    }

    /**
     * Whether a value of the store has an object it could not make (__PHP_Incomplete_Class).
     *
     * @param mixed $value
     */
    protected static function hasIncompleteObject($value): bool
    {
        if ($value instanceof \__PHP_Incomplete_Class) {
            return true;
        }
        if (is_iterable($value)) {
            foreach ($value as $item) {
                if (static::hasIncompleteObject($item)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @var string|null the generation of the cache last read from the database */
    protected static $cacheGeneration;

    /** @var float when it was read (microtime) */
    protected static $cacheGenerationReadAt = 0.0;

    /**
     * The generation of the cache: a value kept in the database (table systems) that changes
     * each time the cache is cleared. What is kept in the cache store is kept under it, so a
     * server whose store was not cleared (two web servers with a file cache each, a worker of
     * the queue) no longer reads what it kept before: it sees the new generation and works the
     * values out again. Read once for a request (again after a second, for a process that
     * runs long).
     */
    public static function cacheGeneration(): string
    {
        $now = microtime(true);
        if (isset(static::$cacheGeneration) && $now - static::$cacheGenerationReadAt < 1.0) {
            return static::$cacheGeneration;
        }
        try {
            $value = \DB::table((new static())->getTable())
                ->where('system_name', Define::SYSTEM_KEY_CACHE_GENERATION)->value('system_value');
        } catch (\Throwable $e) {
            // no database yet (the install): nothing is shared with another server
            $value = null;
        }
        static::$cacheGenerationReadAt = $now;
        return static::$cacheGeneration = strval($value ?? '0');
    }

    /**
     * Forget the generation of the cache read in this process: the next cacheGeneration() reads it from the database.
     * For a process that runs long, at the start of each job of a queue worker: a job that starts within a second of
     * the one before read the generation that one read, and on a store that keeps the values of a generation before
     * (redis, memcached: dropKept() removes them only for files and the database) the definitions and the settings of
     * before a change made meanwhile (one query more for a job).
     */
    public static function forgetCacheGeneration(): void
    {
        static::$cacheGeneration = null;
        static::$cacheGenerationReadAt = 0.0;
    }

    /**
     * A new generation of the cache, for every server of the site (see cacheGeneration).
     * Inside a transaction that is rolled back, the generation of before stays.
     */
    public static function renewCacheGeneration(): string
    {
        $generation = dechex(time()) . bin2hex(random_bytes(4));
        try {
            \DB::table((new static())->getTable())->updateOrInsert(
                ['system_name' => Define::SYSTEM_KEY_CACHE_GENERATION],
                ['system_value' => $generation]
            );
        } catch (\Throwable $e) {
            // no database yet (the install)
            return static::cacheGeneration();
        }
        static::$cacheGenerationReadAt = microtime(true);
        return static::$cacheGeneration = $generation;
    }

    /**
     * The key of a value in the cache store: under the generation of the cache. Without the
     * cache of Exment (EXMENT_USE_CACHE) nothing is read from the store, and the generation
     * is not asked.
     *
     * @param string $key
     */
    protected static function storeKey($key): string
    {
        if (!boolval(config('exment.use_cache', false))) {
            return strval($key);
        }
        return static::STORE_KEY_PREFIX . static::cacheGeneration() . ':' . $key;
    }

    /** what every key of the cache of Exment starts with in the cache store */
    public const STORE_KEY_PREFIX = 'exm:';

    /** the name of the store made for the cache of Exment when the cache of the site is in files */
    public const FILE_STORE = 'exment_kept';

    /**
     * The driver of the cache store of the site (file, redis, database, array...).
     */
    protected static function storeDriver(): string
    {
        $default = strval(config('cache.default'));
        return strval(config("cache.stores.{$default}.driver", $default));
    }

    /**
     * Where the cache of Exment is kept: the cache store of the site. When that is files,
     * a folder of its own inside it ("exment"), so that it can be emptied alone (the files of
     * a store are never removed when their time is over, only when they are read).
     *
     * @return \Illuminate\Contracts\Cache\Repository
     */
    protected static function store()
    {
        return static::keptStore();
    }

    /**
     * The cache store of Exment (see store()), for a value that is kept under a version of its own
     * whether the cache of Exment (EXMENT_USE_CACHE) is used or not (SchemaColumns).
     *
     * @return \Illuminate\Contracts\Cache\Repository
     */
    public static function keptStore()
    {
        if (static::storeDriver() !== 'file') {
            return Cache::store();
        }
        if (is_null(config('cache.stores.' . static::FILE_STORE))) {
            $default = strval(config('cache.default'));
            $settings = (array) config("cache.stores.{$default}");
            $path = strval($settings['path'] ?? storage_path('framework/cache/data'));
            config(['cache.stores.' . static::FILE_STORE => array_merge($settings, [
                'driver' => 'file',
                'path' => $path . DIRECTORY_SEPARATOR . 'exment',
            ])]);
        }
        return Cache::store(static::FILE_STORE);
    }

    /**
     * Remove what the cache of Exment kept on this server, and only that: the rest of the
     * cache store (the count of wrong passwords, the signal to restart the queue, the locks)
     * is not Exment's to clear. A store that drops what is past its time itself (Redis,
     * Memcached) needs nothing: the values of the generation before are no longer read, and
     * go when their time is over (an hour).
     */
    protected static function dropKept(): void
    {
        try {
            $driver = static::storeDriver();
            if ($driver === 'file') {
                // emptied whole: the restart signal of the queue put back (ISS02908)
                \Exceedone\Exment\Services\QueueWorker::keepRestartSignal(function () {
                    static::store()->getStore()->flush();
                });
            } elseif ($driver === 'database') {
                $default = strval(config('cache.default'));
                $prefix = strval(Cache::store()->getStore()->getPrefix()) . static::STORE_KEY_PREFIX;
                \DB::connection(config("cache.stores.{$default}.connection"))
                    ->table(strval(config("cache.stores.{$default}.table", 'cache')))
                    ->where('key', 'like', addcslashes($prefix, '%_\\') . '%')
                    ->delete();
            }
        } catch (\Throwable $e) {
            // the values of the generation before are not read in any case
            \Log::debug('[Exment] the kept cache was not removed: ' . $e->getMessage());
        }
    }

    /**
     * reset Cache
     */

    // @phpstan-ignore-next-line
    public static function clearCache($key = null)
    {
        static::clearRequestSession($key);

        if (!boolval(config('exment.use_cache', false))) {
            return;
        }

        if (!isset($key)) {
            // a new generation: no server of the site reads what it kept before. Then what
            // this server kept is removed (only what is Exment's, see dropKept).
            static::renewCacheGeneration();
            static::dropKept();
        } else {
            static::store()->forget(static::storeKey($key));
        }
    }

    /**
     * Clear the whole cache once the writes of the current transaction are committed.
     * Outside a transaction it clears immediately. A rolled back transaction drops the callback.
     *
     * Use it when the cached data depends on rows written in the same transaction (e.g. the
     * organization membership pivot): clearing before the commit lets a concurrent request
     * rebuild the cache from the old rows.
     *
     * @param string|null $connection connection that performs the writes. null: default connection
     * @return void
     */
    public static function clearCacheAfterCommit(?string $connection = null): void
    {
        // inside withDeferredCacheClear(): once at its end
        if (static::$cacheClearDeferred > 0) {
            static::$cacheClearPending = true;
            return;
        }
        try {
            // Every save of a row asks for it, and a transaction that saves a hundred organizations (an import,
            // a directory sync) cleared the whole cache a hundred times at its commit. The callbacks of one
            // commit run one after the other: the first clears, the others see that a clear of this connection
            // was made since they were asked for and skip (ISS00064 H-17). A callback of a rolled back
            // transaction never runs, so it never makes the others skip.
            $name = (string)($connection ?? '');
            $epoch = static::$cacheClearEpoch[$name] ?? 0;
            \DB::connection($connection)->afterCommit(function () use ($name, $epoch) {
                if ((static::$cacheClearEpoch[$name] ?? 0) !== $epoch) {
                    return;
                }
                static::$cacheClearEpoch[$name] = $epoch + 1;
                static::clearCache();
            });
        } catch (\Throwable $ex) {
            // a connection without a transactions manager (none is set outside the framework)
            static::clearCache();
        }
    }

    /** @var int how many withDeferredCacheClear() blocks are open */
    protected static $cacheClearDeferred = 0;

    /** @var bool a clear was asked for inside the open block */
    protected static $cacheClearPending = false;

    /** @var array<string, int> per connection: the clears that callbacks of clearCacheAfterCommit() made */
    protected static $cacheClearEpoch = [];

    /**
     * Run a bulk job (a directory or single sign-on sync, an import) that saves many rows whose saving asks
     * for the cache to be cleared, and clear it once when the job is over, whatever the number of rows.
     * The cache is not cleared while the job runs: a request that reads it in between sees the data of
     * before the job. Nests; clears at the end of the outermost block, also when the job throws.
     *
     * @param callable $job
     * @return mixed what the job returns
     */
    public static function withDeferredCacheClear(callable $job)
    {
        static::$cacheClearDeferred++;
        try {
            return $job();
        } finally {
            static::$cacheClearDeferred--;
            if (static::$cacheClearDeferred === 0 && static::$cacheClearPending) {
                static::$cacheClearPending = false;
                static::clearCache();
            }
        }
    }

    /**
     * whether System_function keyname
     */

    // @phpstan-ignore-next-line
    public static function hasFunction($name)
    {
        return array_key_exists($name, \Exceedone\Exment\Services\CoreExtensions::systemSettings());
    }


    // @phpstan-ignore-next-line
    public static function get_system_keys($group = null)
    {
        $keys = [];
        foreach (\Exceedone\Exment\Services\CoreExtensions::systemSettings() as $k => $v) {
            if (isset($group)) {
                if (is_string($group)) {
                    $group = [$group];
                }
                if (in_array(array_get($v, 'group'), $group)) {
                    $keys[] = $k;
                }
            } else {
                $keys[] = $k;
            }
        }
        return $keys;
    }

    /**
     * get "systems" table key-value array
     */

    // @phpstan-ignore-next-line
    public static function get_system_values($group = null)
    {
        $array = [];
        foreach (static::get_system_keys($group) as $k) {
            $array[$k] = static::{$k}();
        }

        return $array;
    }


    // @phpstan-ignore-next-line
    protected static function getset_system_value($name, $setting, $argments)
    {
        if (count($argments) > 0) {
            static::set_system_value($name, $setting, $argments[0]);
            return null;
        } else {
            return static::get_system_value($name, $setting);
        }
    }


    // @phpstan-ignore-next-line
    protected static function get_system_value($name, $setting)
    {
        // a file (the logo, the favicon...): the stored path is kept in the cache, and its URL is
        // made for each request. The URL depends on the request (the host, the scheme, the path
        // of the admin screens); a URL kept from another request (a login page, a scheduled
        // job) was a broken link on every page until the cache was cleared (#2686). Its own
        // key, so that a URL kept by an older version is not read as a path.
        if (array_get($setting, 'type') == 'file') {
            $path = static::cache(static::getConfigKey($name) . '_path', function () use ($name) {
                $system = static::recordsCacheBy(['system_name'], [$name])->first();
                return isset($system) ? $system->system_value : null;
            });
            return is_nullorempty($path) ? null : Storage::disk(config('admin.upload.disk'))->url($path);
        }

        $key = static::getConfigKey($name);
        return static::cache($key, function () use ($name, $setting) {
            // by the index of system_name: a scan of every row was run for each setting (ISS00413)
            $system = static::recordsCacheBy(['system_name'], [$name])->first();

            $type = array_get($setting, 'type');
            $value = null;

            // if has data, return setting value or default value
            if (isset($system)) {
                $value = $system->system_value;
            }
            // if don't has data, but has config value in Define, return value from config
            elseif (!is_null(array_get($setting, 'config'))) {
                $value = static::get_config_value($setting);

                // if password, return
                if ($type == 'password') {
                    return $value;
                }
            }
            // if don't has data, but has default value in Define, return default value
            elseif (!is_null(array_get($setting, 'default'))) {
                $value = array_get($setting, 'default');
            }

            if ($type == 'boolean') {
                $value = boolval($value);
            } elseif ($type == 'int') {
                $value = is_null($value) ? null : intval($value);
            } elseif ($type == 'datetime') {
                $value = is_null($value) ? null : new Carbon($value);
            } elseif ($type == 'json') {
                $value = is_null($value) ? [] : json_decode_ex($value);
            } elseif ($type == 'array') {
                $value = is_null($value) ? [] : array_filter(explode(',', $value));
            } elseif ($type == 'file') {
                $value = is_null($value) ? null : Storage::disk(config('admin.upload.disk'))->url($value);
            } elseif ($type == 'password') {
                // every form: the keys of the encrypted columns (ISS02929), APP_KEY (before, ISS00152)
                $value = is_null($value) ? null : \Exceedone\Exment\Services\Encryption\Secrets::decrypt(strval($value));
            }
            return $value;
        });
    }


    /**
     * The value of the config for a setting without a saved value. 'config' is a key, or keys
     * read in order (the first that is set). With 'config_mailer', only while that mailer sends
     * the mail (mail.driver of Laravel 6 or before, else mail.default).
     *
     * @param array<string, mixed> $setting
     * @return mixed
     */
    protected static function get_config_value($setting)
    {
        $mailer = array_get($setting, 'config_mailer');
        if (!is_null($mailer)) {
            $current = Config::get('mail.driver');
            if (is_nullorempty($current)) {
                $current = Config::get('mail.default');
            }
            if ($current !== $mailer) {
                return null;
            }
        }

        foreach ((array) array_get($setting, 'config') as $key) {
            $value = Config::get($key);
            if (!is_null($value)) {
                return $value;
            }
        }
        return null;
    }

    /**
     * The value saved for a setting, without the config or the default (a password stays encrypted).
     *
     * @param string $name
     * @return mixed
     */
    public static function storedValue(string $name)
    {
        $system = static::recordsCacheBy(['system_name'], [$name])->first();
        return isset($system) ? $system->system_value : null;
    }


    // @phpstan-ignore-next-line
    protected static function set_system_value($name, $setting, $value)
    {
        $system = System::firstOrNew(['system_name' => $name]);

        // change set value by type
        $type = array_get($setting, 'type');
        if ($type == 'int') {
            $system->system_value = is_null($value) ? null : intval($value);
        } elseif ($type == 'datetime') {
            if ($value instanceof Carbon) {
                $system->system_value = $value->toDateTimeString();
            } else {
                $system->system_value = is_null($value) ? null : $value;
            }
        } elseif ($type == 'json') {
            $system->system_value = is_null($value) ? null : json_encode($value);
        } elseif ($type == 'array') {
            $system->system_value = is_null($value) ? null : implode(',', array_filter($value));
        } elseif ($type == 'file') {
            $old_value = $system->system_value;
            if (!is_null($value)) {
                $move = array_get($setting, 'move');
                $exmentfile = ExmentFile::storeAs(FileType::SYSTEM, $value, $move, $value->getClientOriginalName());
                $system->system_value = $exmentfile->path;
            }

            // remove old file
            if (!is_null($value) && !is_null($old_value)) {
                Storage::disk(config('admin.upload.disk'))->delete($old_value);
            }
        } elseif ($type == 'password') {
            // with the keys of the encrypted columns when the site has them (ISS02929; every password
            // setting since ISS00152), else with APP_KEY (the bare payload, as before)
            $system->system_value = is_null($value) ? null : \Exceedone\Exment\Services\Encryption\Secrets::encrypt(strval($value), false);
        } else {
            $system->system_value = $value;
        }
        $system->saveOrFail();

        return $system;
    }

    /**
     * destory value
     */

    // @phpstan-ignore-next-line
    public static function deleteValue($name)
    {
        $system = System::find($name);
        if (!isset($system)) {
            return;
        }

        // @phpstan-ignore-next-line
        $old_value = $system->system_value;

        // change set value by type
        $setting = \Exceedone\Exment\Services\CoreExtensions::systemSettings()[$name];
        $type = array_get($setting, 'type');

        if ($type == 'file') {
            // remove old file
            if (!is_null($old_value)) {
                ExmentFile::deleteFileInfo($old_value);
            }
        }

        // @phpstan-ignore-next-line
        $system->system_value = null;

        // @phpstan-ignore-next-line
        $system->save();

        return $system;
    }


    // @phpstan-ignore-next-line
    protected static function getConfigKey($name)
    {
        return sprintf(Define::SYSTEM_KEY_SESSION_SYSTEM_CONFIG, $name);
    }
}
