<?php

return [

    'locale' => env('APP_LOCALE', config('app.locale')),

    'timezone' => env('APP_TIMEZONE', config('app.timezone')),

    'system_locale_options' => env('EXMENT_SYSTEM_LOCALE_OPTIONS'),

    // the language of the browser (Accept-Language) for a user who has not chosen one (ISS02835).
    // Not set: the system setting (System → Advanced, on by default). Set (true / false): wins over the setting.
    'locale_from_browser' => env('EXMENT_LOCALE_FROM_BROWSER'),



    /*
    |--------------------------------------------------------------------------
    | composer path
    |--------------------------------------------------------------------------
    |
    | If select composer path, set composer path
    |
    */
    'composer_path' => env('EXMENT_COMPOSER_PATH'),

    /*
    |--------------------------------------------------------------------------
    | php artisan exment:upgrade
    |--------------------------------------------------------------------------
    |
    | (php artisan exment:update does the same when something needs fixing.)
    | The command that updates the site to the newest version of its line in one
    | step (composer.json, composer update, exment:update). true: on, false: off.
    | Not set: on, except on a server whose updates are done by its operator (the
    | update button off, EXMENT_TUNING_SERVER_ACTIONS=false or the tuning locked,
    | e.g. a SaaS). composer is never run from the screens.
    |
    */
    'upgrade_command' => env('EXMENT_UPGRADE_COMMAND'),

    /*
    |--------------------------------------------------------------------------
    | composer from php artisan exment:update
    |--------------------------------------------------------------------------
    |
    | When composer.json or the packages keep the site from the newest version of
    | its line (aacotroneo/laravel-saml2 or old SAML libraries, one version of
    | Exment, the advisory of TCPDF), "php artisan exment:update" fixes composer.json and runs
    | composer itself (as exment:upgrade). false: never (the server runs composer
    | itself, e.g. Docker images, a SaaS, the update scripts of exment.net; the
    | same as --no-composer). Not set: as EXMENT_UPGRADE_COMMAND (off on a server
    | whose updates are done by its operator).
    |
    */
    'update_runs_composer' => env('EXMENT_UPDATE_RUNS_COMPOSER'),

    /*
    |--------------------------------------------------------------------------
    | setup token of the web installer
    |--------------------------------------------------------------------------
    |
    | The sha256 (64 hex) of a one-time token. When it is set, the web installer asks for the
    | token before the database step. installer/linux/install.sh sets it and writes the token
    | to a file only root can read.
    |
    */
    'setup_token_sha256' => env('EXMENT_SETUP_TOKEN_SHA256'),

    /*
    |--------------------------------------------------------------------------
    | Plugin upload / code editing
    |--------------------------------------------------------------------------
    |
    | Whether users may upload, install (from market) or edit plugin code.
    | Installing/editing a plugin executes arbitrary PHP on the server, so in
    | shared/multi-tenant deployments this should be set to false and plugins
    | provisioned out-of-band by the operator.
    |
    */
    'plugin_upload_enabled' => env('EXMENT_PLUGIN_UPLOAD_ENABLED', true),


    /*
    |--------------------------------------------------------------------------
    | Use API
    |--------------------------------------------------------------------------
    |
    | Whether use exment API.
    |
    */
    'api' => env('EXMENT_API', false),

    /*
    |--------------------------------------------------------------------------
    | Use Cache
    |--------------------------------------------------------------------------
    |
    | Whether use exment cache.
    |
    */
    'use_cache' => env('EXMENT_USE_CACHE', false),

    /*
    |--------------------------------------------------------------------------
    | Tuning: server-wide buttons
    |--------------------------------------------------------------------------
    |
    | Whether the tuning page (Admin Setting > Tuning) may change a setting of the
    | whole server from its buttons (make or remove the config cache).
    | Set false where several sites share the code (a multi-tenant server).
    |
    */
    'tuning_server_actions' => env('EXMENT_TUNING_SERVER_ACTIONS', true),

    /*
    |--------------------------------------------------------------------------
    | Tuning: from how many rows a table counts as large
    |--------------------------------------------------------------------------
    |
    | The tuning page and the performance advice look only at the tables with
    | this many rows or more (search index, columns to index, heavy views,
    | regular columns). Default 10000; never under 100. A smaller number shows
    | the advice on a small site (a test site); the texts of the pages still
    | say "10,000 rows".
    |
    */
    'tuning' => [
        'large_rows' => env('EXMENT_TUNING_LARGE_ROWS', 10000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Security check: the address of the site, seen from this server
    |--------------------------------------------------------------------------
    |
    | The security check asks the site for some pages (headers, files that must not be seen).
    | It uses APP_URL; set this when that address cannot be reached from the server itself
    | (in a container, for example http://web for docker-exment).
    */
    'site_probe_url' => env('EXMENT_SITE_PROBE_URL'),

    /*
    |--------------------------------------------------------------------------
    | Security check: the APP_KEY of the download zip
    |--------------------------------------------------------------------------
    |
    | The zip of Exment writes here the SHA-256 of the APP_KEY in its .env. While APP_KEY is still
    | that one (php artisan key:generate was not run), the security check says so.
    */
    'shipped_app_key_sha256' => env('EXMENT_SHIPPED_APP_KEY_SHA256'),

    /*
    |--------------------------------------------------------------------------
    | Chart of a list view: max rows
    |--------------------------------------------------------------------------
    |
    | A chart of a list view draws one point per row. It reads at most this many
    | rows and says so when there are more (ISS00169: 5000 by default, more points
    | than a chart can show; before 7.2.6 every row was read and a large table ran
    | out of memory or time). 0 = no limit. A chart of a large table is better made
    | with a summary view.
    |
    */
    'chart_list_max_rows' => env('EXMENT_CHART_LIST_MAX_ROWS', 5000),

    /*
    |--------------------------------------------------------------------------
    | Dashboard aggregation cache
    |--------------------------------------------------------------------------
    |
    | Keep the rows a chart of a summary view aggregates for this many seconds
    | (0 = off: aggregate on every load). Each viewer has their own. Saving or
    | deleting a row aggregates again; a change the models do not see (a share,
    | a membership, a direct SQL) shows when the rows expire.
    |
    */
    'dashboard_cache_seconds' => env('EXMENT_DASHBOARD_CACHE_SECONDS', 0),

    /*
    |--------------------------------------------------------------------------
    | Directory
    |--------------------------------------------------------------------------
    |
    | set exment directory
    |
    */
    'directory' => app_path('Exment'),

    /*
    |--------------------------------------------------------------------------
    | Bootstrap Path
    |--------------------------------------------------------------------------
    |
    | set exment bootstrap path.
    |
    */
    'bootstrap' => app_path('Exment/bootstrap.php'),

    /*
    |--------------------------------------------------------------------------
    | diable exment exception handler
    |--------------------------------------------------------------------------
    |
    */
    'disable_exment_exception_handler' => env('EXMENT_DISABLE_EXMENT_EXCEPTION_HANDLER', false),

    /*
    |--------------------------------------------------------------------------
    | exment debug mode request
    |--------------------------------------------------------------------------
    |
    | if true, log request in laravel.log
    |
    */
    'debugmode_request' => env('EXMENT_DEBUG_MODE_REQUEST', false),

    /*
    |--------------------------------------------------------------------------
    | exment debug mode sql
    |--------------------------------------------------------------------------
    |
    | if true, log sql in laravel.log
    |
    */
    'debugmode_sql' => env('EXMENT_DEBUG_MODE_SQL', false),

    /*
    |--------------------------------------------------------------------------
    | exment debug mode add function in sql
    |--------------------------------------------------------------------------
    |
    | if true, function details when calling sql in laravel.log
    |
    */
    'debugmode_sqlfunction' => env('EXMENT_DEBUG_MODE_SQLFUNCTION', false),

    /*
    |--------------------------------------------------------------------------
    | exment debug mode add function in sql
    |--------------------------------------------------------------------------
    |
    | if true, function details when calling sql in laravel.log. (only 1 function)
    |
    */
    'debugmode_sqlfunction1' => env('EXMENT_DEBUG_MODE_SQLFUNCTION1', false),

    /*
    |--------------------------------------------------------------------------
    | exment debug mode schedule
    |--------------------------------------------------------------------------
    |
    | if true, log schedule in laravel.log
    |
    */
    'debugmode_schedule' => env('EXMENT_DEBUG_MODE_SCHEDULE', false),

    /*
    |--------------------------------------------------------------------------
    | driver
    |--------------------------------------------------------------------------
    |
    | file upload driver
    |
    */
    'driver' => [
        'exment' => env('EXMENT_DRIVER_EXMENT', 'local'),
        'backup' => env('EXMENT_DRIVER_BACKUP', 'local'),
        'plugin' => env('EXMENT_DRIVER_PLUGIN', 'local'),
        'template' => env('EXMENT_DRIVER_TEMPLATE', 'local'),
    ],

    'rootpath' => [
        's3' => [
            'exment' => env('AWS_BUCKET_EXMENT'),
            'backup' => env('AWS_BUCKET_BACKUP'),
            'plugin' => env('AWS_BUCKET_PLUGIN'),
            'template' => env('AWS_BUCKET_TEMPLATE'),
        ],
        'azure' => [
            'exment' => env('AZURE_STORAGE_CONTAINER_EXMENT'),
            'backup' => env('AZURE_STORAGE_CONTAINER_BACKUP'),
            'plugin' => env('AZURE_STORAGE_CONTAINER_PLUGIN'),
            'template' => env('AZURE_STORAGE_CONTAINER_TEMPLATE'),
        ],
        'ftp' => [
            'exment' => env('FTP_ROOT_EXMENT'),
            'backup' => env('FTP_ROOT_BACKUP'),
            'plugin' => env('FTP_ROOT_PLUGIN'),
            'template' => env('FTP_ROOT_TEMPLATE'),
        ],
        'sftp' => [
            'exment' => env('SFTP_ROOT_EXMENT'),
            'backup' => env('SFTP_ROOT_BACKUP'),
            'plugin' => env('SFTP_ROOT_PLUGIN'),
            'template' => env('SFTP_ROOT_TEMPLATE'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | file download temporary url minutes
    |--------------------------------------------------------------------------
    |
    | How long the signed url used to download a file from a cloud storage stays valid.
    | The storage checks it when the download starts, so a download already running is not
    | cut when the url expires. But a download interrupted by a network problem is restarted
    | with the same url, and that fails once the url has expired.
    |
    */
    'file_download_temporary_url_minutes' => env('EXMENT_FILE_DOWNLOAD_TEMPORARY_URL_MINUTES', 15),

    /*
    |--------------------------------------------------------------------------
    | File stream max bytes
    |--------------------------------------------------------------------------
    |
    | A file of a cloud storage asked with ?stream=1 (a page that reads it with JavaScript, e.g.
    | the preview of an attachment) is sent through the server up to this size, because the
    | storage does not let the page read it (CORS). A larger one is sent from the storage.
    | 0: never.
    |
    */
    'file_stream_max_bytes' => env('EXMENT_FILE_STREAM_MAX_BYTES', 20 * 1024 * 1024),

    /*
    |--------------------------------------------------------------------------
    | password rule
    |--------------------------------------------------------------------------
    |
    | password rule for login
    |
    */
    'password_rule' => [
        // set regex rule
        'rule' => env('EXMENT_PASSWORD_RULE', '^[ -~]+$'),
        // set min length
        'min' => env('EXMENT_PASSWORD_RULE_MIN', '8'),
        // set max length (64: long pass phrases can be used)
        'max' => env('EXMENT_PASSWORD_RULE_MAX', '64'),
    ],

    /*
    |--------------------------------------------------------------------------
    | password policy for a new site
    |--------------------------------------------------------------------------
    |
    | true: a new site starts with the recommended password policy (Login
    | settings): complex passwords, a change at the first login and no reuse
    | of the last 5 passwords. Set when the site is initialized; a site that
    | is there already is not changed. An administrator can change them later.
    |
    */
    'password_policy_new_site' => env('EXMENT_PASSWORD_POLICY_NEW_SITE', false),

    /*
    |--------------------------------------------------------------------------
    | remove response space
    |--------------------------------------------------------------------------
    |
    | If true, remove response space.
    |
    */
    'remove_response_space' => env('EXMENT_REMOVE_RESPONSE_SPACE', false),

    /*
    |--------------------------------------------------------------------------
    | organization_deeps
    |--------------------------------------------------------------------------
    |
    | set organization deep length.
    |
    */
    'organization_deeps' => env('EXMENT_ORGANIZATION_DEEPS', 4),

    /*
    |--------------------------------------------------------------------------
    | show_organization_tree
    |--------------------------------------------------------------------------
    |
    | whether showing organization tree
    |
    */
    'show_organization_tree' => env('EXMENT_SHOW_ORGANIZATION_TREE', false),

    /*
    |--------------------------------------------------------------------------
    | Dashboard Rows
    |--------------------------------------------------------------------------
    |
    | dashboard max row count
    |
    */
    'dashboard_rows' => env('EXMENT_DASHBOARD_ROWS', 4),

    /*
    |--------------------------------------------------------------------------
    | The boxes about Exment itself, for everyone
    |--------------------------------------------------------------------------
    |
    | Who sees the boxes "Guidelines" and "Exment News" of the dashboard made at the
    | install. Not set (null): as the system setting says ("Show the guidelines and the
    | news to the system administrators only": on for a site installed with 8.0.0 or
    | later, off for a site installed before). true: all users, whatever the setting.
    | false: the system administrators only, whatever the setting.
    |
    */
    'dashboard_guide_for_all' => env('EXMENT_DASHBOARD_GUIDE_FOR_ALL'),

    /*
    |--------------------------------------------------------------------------
    | Disable Latest version Dashboard
    |--------------------------------------------------------------------------
    |
    | If true, disable showing latest version on dashboard
    |
    */
    'disable_latest_version_dashboard' => env('EXMENT_DISABLE_LATEST_VERSION_DASHBOARD', false),

    /*
    |--------------------------------------------------------------------------
    | Upgrade Block Fix Command
    |--------------------------------------------------------------------------
    |
    | When composer.json keeps composer update from bringing a new version of Exment
    | (UpgradeBlockSecurity), the dashboard shows this command to the system administrators
    | (the same with composer is shown folded, for a server where it cannot be used).
    |
    */
    'upgrade_block_fix_command' => env('EXMENT_UPGRADE_BLOCK_FIX_COMMAND', 'php artisan exment:update'),

    /*
    |--------------------------------------------------------------------------
    | Manual Url
    |--------------------------------------------------------------------------
    |
    | set dashboard manual base url
    |
    */
    'manual_url' => env('EXMENT_MANUAL_URL', 'https://exment.net/docs/#/'),

    /*
    |--------------------------------------------------------------------------
    | Template Search Url[WIP]
    |--------------------------------------------------------------------------
    |
    | set template search url.
    | We can search all templates. (WIP)
    |
    */
    'template_search_url' => env('EXMENT_TEMPLATE_SEARCH_URL', 'https://exment-manage.exment.net/api/template'),

    /*
    |--------------------------------------------------------------------------
    | Show Default Login Provider
    |--------------------------------------------------------------------------
    |
    | If you set SSO login provider, whether showing exment default login provider.
    |
    */
    'show_default_login_provider' => env('EXMENT_SHOW_DEFAULT_LOGIN_PROVIDER', true),

    /*
    |--------------------------------------------------------------------------
    | Disabled custom login
    |--------------------------------------------------------------------------
    |
    | Disabled custom login force
    |
    */
    'custom_login_disabled' => env('EXMENT_CUSTOM_LOGIN_DISABLED', false),

    /*
    |--------------------------------------------------------------------------
    | exment use 2 factor
    |--------------------------------------------------------------------------
    |
    | if true, use 2 factor login.
    |
    */
    'login_use_2factor' =>  env('EXMENT_LOGIN_USE_2FACTOR', false),

    /*
    |--------------------------------------------------------------------------
    | 2factor Valid Period
    |--------------------------------------------------------------------------
    |
    */
    'login_2factor_valid_period' =>  env('EXMENT_LOGIN_2FACTOR_VALID_PERIOD', 10),

    // the 2-step verification required (a hosted service): on whatever the screen says, and the
    // screen cannot turn it off. The logins by SSO (SAML, OAuth) are not asked, as before.
    'login_2factor_required' => env('EXMENT_LOGIN_2FACTOR_REQUIRED', false),

    // the days a user may put off the registration of the 2-step verification after it is turned
    // on, when the screen has no value (0: none, as before)
    'login_2factor_grace_days' => env('EXMENT_LOGIN_2FACTOR_GRACE_DAYS', 0),

    // the mails of the 2-step verification: the country and the region from the headers of the CDN in
    // front of the site (CloudFront, Cloudflare). Only with a CDN that sets them: anyone could send them.
    'login_location_headers' => env('EXMENT_LOGIN_LOCATION_HEADERS', false),

    /*
    |--------------------------------------------------------------------------
    | Login Provider
    |--------------------------------------------------------------------------
    |
    | Set key names SSO login privider
    |
    */
    'login_providers' => env('EXMENT_LOGIN_PROVIDERS', []),

    /*
    |--------------------------------------------------------------------------
    | Disable login header logo
    |--------------------------------------------------------------------------
    |
    */
    'disable_login_header_logo' => env('EXMENT_DISABLE_LOGIN_HEADER_LOGO', false),

    /*
    |--------------------------------------------------------------------------
    | Revision Count Default
    |--------------------------------------------------------------------------
    |
    | Set default rivision count.
    |
    */
    'revision_count_default' => env('EXMENT_REVISION_COUNT', 100),

    /*
    |--------------------------------------------------------------------------
    | Backup info
    |--------------------------------------------------------------------------
    |
    | Difinition exment backup
    |
    */
    'backup_info' => [
        'mysql_dir' => env('EXMENT_MYSQL_BIN_DIR'),
        // extra options of the client commands, separated by spaces (each one is escaped), e.g.
        // "--ssl-mode=DISABLED" (MySQL client) or "--skip-ssl-verify-server-cert" (MariaDB client).
        // The TLS files of the PDO options the connection has (MYSQL_ATTR_SSL_CA of .env) are
        // given to the commands first, as --ssl-ca (and --ssl-capath / --ssl-cert / --ssl-key /
        // --ssl-cipher when the options have them; the --ssl-capath of the MariaDB client works only
        // when it is built with OpenSSL); these options come after them and can change them.
        // MYSQL_ATTR_SSL_VERIFY_SERVER_CERT, when the options have it (true or false), is given as
        // --ssl-verify-server-cert / --skip-ssl-verify-server-cert (MariaDB client) or
        // --ssl-mode=VERIFY_IDENTITY / --ssl-mode=REQUIRED (MySQL client). When it is false, the CA
        // (--ssl-ca / --ssl-capath) is not given: the clients check the chain with it, PDO does not.
        // Without any TLS option, PDO connects without TLS, but the MariaDB client 11.4 or later uses
        // TLS by default: it is given --skip-ssl (unless these options have a TLS option, e.g. --ssl).
        'dump_options' => env('EXMENT_DB_DUMP_OPTIONS'),
        'restore_options' => env('EXMENT_DB_RESTORE_OPTIONS'),
        'def_file' => 'table_definition.sql',
        // more tables whose rows are not in a backup (their definition is), separated by commas:
        // data made again from elsewhere. The postal codes (postal_codes) are never in it.
        'exclude_data_tables' => env('EXMENT_BACKUP_EXCLUDE_DATA_TABLES'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Storage usage (ISS03075: the page "Storage usage")
    |--------------------------------------------------------------------------
    |
    | tmp_min_age_minutes: the temporary files can be deleted on the page only when not changed
    |   for this long (at least 60), so an import, an export or a form being filled keeps its files.
    |
    */
    'storage_usage' => [
        'tmp_min_age_minutes' => env('EXMENT_STORAGE_TMP_MIN_AGE_MINUTES', 1440),
    ],

    /*
    |--------------------------------------------------------------------------
    | The runs of the backup and the restore (ISS02943)
    |--------------------------------------------------------------------------
    |
    | use_queue: a backup of the screen goes to the queue when its worker runs (else it runs in
    |   the request, as before). A restore always runs where it is asked.
    | stale_minutes: a run without a heartbeat for this long has stopped ("stalled"): another may
    |   start.
    | keep_runs: the runs kept in the history (with their logs).
    | log_max_bytes: the size of the log of a run; then only its warnings and errors.
    | notify: the result told to the system administrators (the bell and a mail).
    | job_timeout: the seconds a backup of the queue may take.
    |
    */
    'backup' => [
        'use_queue' => env('EXMENT_BACKUP_USE_QUEUE', true),
        'stale_minutes' => env('EXMENT_BACKUP_STALE_MINUTES', 30),
        'keep_runs' => env('EXMENT_BACKUP_KEEP_RUNS', 100),
        'log_max_bytes' => env('EXMENT_BACKUP_LOG_MAX_BYTES', 1048576),
        'notify' => env('EXMENT_BACKUP_NOTIFY', true),
        'job_timeout' => env('EXMENT_BACKUP_JOB_TIMEOUT', 21600),
        'save_interval' => 1.0,
        // the backups made before a restore that are kept
        'keep_safety' => env('EXMENT_BACKUP_KEEP_SAFETY', 3),
        // a restore does not write again a file that is the same already (its size and its hash)
        'skip_unchanged' => env('EXMENT_BACKUP_SKIP_UNCHANGED', true),
        // the free space of the backup disk shown as low under this (or two of the largest backup)
        'low_free_bytes' => env('EXMENT_BACKUP_LOW_FREE_BYTES', 1073741824),
        // a backup is checked before it is restored (its sha256, every entry read)
        'verify' => env('EXMENT_BACKUP_VERIFY', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Notify Saved Skip Minutes
    |--------------------------------------------------------------------------
    |
    | The time to send an email again when sending an email to the same data before.
    | 0 (default): every save is told (as in 7.3). With 5, a save within 5 minutes
    | of the mail before for the same record (the "created" one too) is not told.
    |
    | A new key: the config/exment.php copied to a site has the old one,
    | 'notify_saved_skip_minutes' => env('EXMENT_NOTIFY_SAVED_SKIP_MINUTES', 5),
    | which is not read any more (its 5 stopped the "updated" notifications).
    | The .env value EXMENT_NOTIFY_SAVED_SKIP_MINUTES is still used.
    |
    */
    'notify_update_skip_minutes' => env('EXMENT_NOTIFY_SAVED_SKIP_MINUTES', 0),

    /*
    |--------------------------------------------------------------------------
    | Notify skip self target
    |--------------------------------------------------------------------------
    |
    | If data update, and send user if login user, whether skip notify.
    |
    */
    'notify_skip_self_target' => env('EXMENT_NOTIFY_SKIP_SELF_TARGET', true),

    /*
    |--------------------------------------------------------------------------
    | Notify navbar
    |--------------------------------------------------------------------------
    |
    | Show notify navbar
    |
    */
    'notify_navbar' => env('EXMENT_NOTIFY_NAVBAR', true),

    /*
    |--------------------------------------------------------------------------
    | Notify navbar interval
    |--------------------------------------------------------------------------
    |
    | How often the bell asks for new notifications, in seconds (at least 30).
    | The open tabs of one browser share one poll, and a hidden tab does not ask.
    |
    */
    'notify_navbar_interval' => env('EXMENT_NOTIFY_NAVBAR_INTERVAL', 60),

    /*
    |--------------------------------------------------------------------------
    | Workflow task navbar
    |--------------------------------------------------------------------------
    |
    | Show the un-actioned workflow task navbar icon
    |
    */
    'workflow_task_navbar' => env('EXMENT_WORKFLOW_TASK_NAVBAR', true),

    /*
    |--------------------------------------------------------------------------
    | Workflow task navbar interval
    |--------------------------------------------------------------------------
    |
    | How often (SECONDS) the browser re-fetches the workflow task badge.
    | Default 300 (5 minutes). Values below 30 are raised to 30: this endpoint scans
    | every pending record of every workflow table, once per logged-in browser.
    |
    */
    'workflow_task_navbar_interval' => env('EXMENT_WORKFLOW_TASK_NAVBAR_INTERVAL', 300),

    /*
    |--------------------------------------------------------------------------
    | Same organization workflow notify
    |--------------------------------------------------------------------------
    |
    | When a member of an assigned organization executes a workflow action, also
    | notify the other members of that organization. The notification body contains
    | the record label, so set false to keep it off other members' navbar.
    |
    */
    'same_org_workflow_notify' => env('EXMENT_SAME_ORG_WORKFLOW_NOTIFY', true),

    /*
    |--------------------------------------------------------------------------
    | Chart BackgroundColor
    |--------------------------------------------------------------------------
    |
    | The colors showing chart background
    |
    */
    'chart_backgroundColor' => env('EXMENT_CHART_BG_COLOR', '#FF6384,#36A2EB,#FFCE56,#339900,#ff6633,#cc0099'),

    /*
    |--------------------------------------------------------------------------
    | Search List Link Filter
    |--------------------------------------------------------------------------
    |
    | Keyword Search or relation search, if click list button, show filtered list.
    | If true, filtered
    |
    */
    'search_list_link_filter' => env('EXMENT_SEARCH_LIST_LINK_FILTER', true),

    /*
    |--------------------------------------------------------------------------
    | Filter Search Full
    |--------------------------------------------------------------------------
    |
    | Default is forward match search.
    | If true, full search
    |
    */
    'filter_search_full' => env('EXMENT_FILTER_SEARCH_FULL', false),

    /*
    |--------------------------------------------------------------------------
    | Keyword Search Count
    |--------------------------------------------------------------------------
    |
    | Set max size keyword search (for performance)
    |
    */
    'keyword_search_count' => env('EXMENT_KEYWORD_SEARCH_COUNT', 1000),

    /*
    |--------------------------------------------------------------------------
    | Keyword Search Relation Count
    |--------------------------------------------------------------------------
    |
    | Set max size relation search (for performance)
    |
    */
    'keyword_search_relation_count' => env('EXMENT_KEYWORD_SEARCH_RELATION_COUNT', 5000),

    /*
    |--------------------------------------------------------------------------
    | Calendar Max size Count
    |--------------------------------------------------------------------------
    |
    | Set max size calendar (for performance)
    |
    */
    'calendar_max_size_count' => env('EXMENT_CALENDAR_MAX_SIZE_COUNT', 300),

    /*
    |--------------------------------------------------------------------------
    | Kanban Max size Count
    |--------------------------------------------------------------------------
    |
    | Default max records drawn on a kanban board (for performance).
    | Each view can override it with its own "kanban_max_count" setting.
    |
    */
    'kanban_max_size_count' => env('EXMENT_KANBAN_MAX_SIZE_COUNT', 300),

    /*
    |--------------------------------------------------------------------------
    | Calendar Data get value
    |--------------------------------------------------------------------------
    |
    | Whether get data value
    |
    */
    'calendar_data_get_value' => env('EXMENT_CALENDAR_DATA_GET_VALUE', false),

    /*
    |--------------------------------------------------------------------------
    | Search Filter Ajax
    |--------------------------------------------------------------------------
    |
    | Custom Value's filter as ajax
    |
    */
    'custom_value_filter_ajax' => env('EXMENT_CUSTOM_VALUE_FILTER_AJAX', true),

    /*
    |--------------------------------------------------------------------------
    | Sort of date columns
    |--------------------------------------------------------------------------
    |
    | A date / datetime / time column with the search index is sorted by its index
    | column as it is (the text 'YYYY-MM-DD' ...), so the index is used.
    | true: sort by CAST(<column> AS date / datetime / time) as before
    | (for a site that holds values in another form, written without a save).
    |
    */
    'sort_date_cast' => env('EXMENT_SORT_DATE_CAST', false),

    /*
    |--------------------------------------------------------------------------
    | Sort and range filters of number columns
    |--------------------------------------------------------------------------
    |
    | A number column (integer, decimal, currency) with the search index is sorted
    | and filtered by its numeric index column (column_<id>_n) where the table has
    | it, so the index is used. The column is made when a search index is newly made
    | and by "php artisan exment:index-numeric"; never by an update.
    | true: CAST(<column> AS signed / decimal) everywhere, as before (the numeric
    | index columns are still made, not read).
    |
    */
    'sort_number_cast' => env('EXMENT_SORT_NUMBER_CAST', false),

    /*
    |--------------------------------------------------------------------------
    | search document
    |--------------------------------------------------------------------------
    |
    | Whether searching document file
    |
    */
    'search_document' => env('EXMENT_SEARCH_DOCUMENT', false),

    /*
    |--------------------------------------------------------------------------
    | Mail Setting From env file
    |--------------------------------------------------------------------------
    |
    | if false, not use mail setting on system contoller
    |
    */
    'mail_setting_env_force' => env('EXMENT_MAIL_SETTING_ENV_FORCE', false),

    /*
    |--------------------------------------------------------------------------
    | Demo mode
    |--------------------------------------------------------------------------
    |
    | For a public demo site that publishes its login. If true, operations that run code
    | on the server, change the server, send anything outside or show secrets are refused,
    | even for the system administrator: plugin upload and code editing, backup, template
    | import, mail / login / API settings, password changes and so on.
    | Mail is written to the log only, and Slack, Teams and LINE messages are not sent.
    | Console commands (ex. a nightly restore by cron) are not limited.
    | See Exceedone\Exment\Services\DemoMode for the full list.
    |
    */
    'demo_mode' => env('EXMENT_DEMO_MODE', false),

    /*
    |--------------------------------------------------------------------------
    | The access by country (ISS00103)
    |--------------------------------------------------------------------------
    |
    | disabled: true turns the access by country off whatever the settings say (the way back when
    | the administrators shut themselves out; or php artisan exment:country-filter --disable).
    | data_path: where the data of the countries is kept (a SaaS: one place for all its sites).
    | auto_update: false when the data is taken elsewhere (a SaaS: once, on the host).
    |
    */
    'country_filter' => [
        'disabled' => env('EXMENT_COUNTRY_FILTER_DISABLED', false),
        'data_path' => env('EXMENT_GEOIP_DATA_PATH'),
        'auto_update' => env('EXMENT_GEOIP_AUTO_UPDATE', true),
        // the .htaccess the lines are written in (stage 2): public/.htaccess when empty
        'htaccess_path' => env('EXMENT_COUNTRY_FILTER_HTACCESS_PATH'),
        // the blocks written in .htaccess at most (Apache reads it at every request); more: Laravel alone
        'htaccess_max' => env('EXMENT_COUNTRY_FILTER_HTACCESS_MAX', 5000),
    ],

    /*
    |--------------------------------------------------------------------------
    | features locked
    |--------------------------------------------------------------------------
    |
    | The features the server keeps off, whatever the administrators of the
    | site choose in Admin setting → Feature management (a comma list of
    | keys, as "file_server,studio"). For a SaaS that does not offer them.
    |
    */
    'features_locked' => env('EXMENT_FEATURES_LOCKED', ''),

    /*
    |--------------------------------------------------------------------------
    | The scheduled jobs shifted per site
    |--------------------------------------------------------------------------
    |
    | For a server with many sites (a SaaS): the jobs of Exment at a time of the day or of the hour
    | start 0 to schedule_spread_minutes minutes later, the same for a site every time (from
    | schedule_spread_seed, else APP_URL), so that the sites do not all start at once. 0: not shifted.
    | A daily job set near midnight may so start after midnight, on the next date (a job that reads
    | "today" then reads the next day); a monthly or weekly one is not moved past midnight.
    |
    */
    'schedule_spread_minutes' => env('EXMENT_SCHEDULE_SPREAD_MINUTES', 0),
    'schedule_spread_seed' => env('EXMENT_SCHEDULE_SPREAD_SEED'),

    /*
    |--------------------------------------------------------------------------
    | The scheduled jobs with nothing to do
    |--------------------------------------------------------------------------
    |
    | schedule:run does not start a job that has nothing to do now (the planned start and end of a
    | maintenance when none is planned, the seal of the logs while it is not used, the data sync
    | before a mapping's time, a batch plugin that says so): each job is a PHP process that boots
    | Exment. false: every job is started at its time, as before.
    |
    */
    'schedule_skip_idle' => env('EXMENT_SCHEDULE_SKIP_IDLE', true),

    /*
    |--------------------------------------------------------------------------
    | maintenance mode: the operator's file
    |--------------------------------------------------------------------------
    |
    | The file of the operator's maintenance (`php artisan exment:maintenance
    | on --operator`). The screens of the site cannot change it. Empty:
    | storage/framework/exment-maintenance.json. A comma list is read in
    | order (as a file of the site, then one of all the sites of the server);
    | the command writes the first. Keep them where only the server's
    | operator may write.
    |
    */
    'maintenance_operator_file' => env('EXMENT_MAINTENANCE_OPERATOR_FILE', ''),

    // the paths (exact, GET and HEAD) a maintenance does not stop: the health
    // check of a load balancer. "/" only sends on to the login.
    'maintenance_exempt_paths' => env('EXMENT_MAINTENANCE_EXEMPT_PATHS', '/,/up'),

    /*
    |--------------------------------------------------------------------------
    | the plugins bundled with Exment, the id of the site
    |--------------------------------------------------------------------------
    |
    | bundled_plugins_path: the folder of the signed releases of the free
    | official plugins (default: "releases" of exceedone/exment-plugins-release).
    | site_id: the id of the site, when it is given from outside (a SaaS: the
    | uuid of the tenant). Without it, the one made once by Exment is used.
    |
    */
    'bundled_plugins_path' => env('EXMENT_BUNDLED_PLUGINS_PATH'),
    // false: no "use this version" / "back to the version before" (a SaaS keeps the versions to itself)
    'bundled_plugins_updates' => env('EXMENT_BUNDLED_PLUGINS_UPDATES', true),
    'site_id' => env('EXMENT_SITE_ID'),

    /*
    |--------------------------------------------------------------------------
    | Login throttle
    |--------------------------------------------------------------------------
    |
    | Whether check login throttle. If true, and too many login attempts, cannot login.
    |
    */
    'throttle' => env('EXMENT_THROTTLE', true),

    /*
    |--------------------------------------------------------------------------
    | Login Max Attempts
    |--------------------------------------------------------------------------
    |
    | If you fail to login after this number of times, will not be able to login for a certain period of time.
    |
    */
    'max_attempts' => env('EXMENT_MAX_ATTEMPTS', 5),

    /*
    |--------------------------------------------------------------------------
    | SAML Response Max Bytes
    |--------------------------------------------------------------------------
    |
    | The largest SAML response (decoded, in bytes) the ACS accepts. A larger one is refused before
    | it is processed.
    |
    */
    'saml_response_max_bytes' => env('EXMENT_SAML_RESPONSE_MAX_BYTES', 524288),

    /*
    |--------------------------------------------------------------------------
    | Login Decay Minutes
    |--------------------------------------------------------------------------
    |
    | It is time (minutes) that can not log in.
    |
    */
    'decay_minutes' => env('EXMENT_DECAY_MINUTES', 60),

    /*
    |--------------------------------------------------------------------------
    | IPv6 prefix of the rate limits
    |--------------------------------------------------------------------------
    |
    | The rate limits and the login lockouts count an IPv6 address as its network of this
    | prefix (a client has a /64 and can take a new address in it for every try). 128 counts
    | each address.
    |
    */
    'ipv6_limit_prefix' => env('EXMENT_IPV6_LIMIT_PREFIX', 64),

    /*
    |--------------------------------------------------------------------------
    | session Expire On Close
    |--------------------------------------------------------------------------
    |
    | If true, if close browser, logout
    |
    */
    'session_expire_on_close' => env('EXMENT_SESSION_EXPIRE_ON_CLOSE', false),

    /*
    |--------------------------------------------------------------------------
    | SELECT TABLE LIMIT COUNT
    |--------------------------------------------------------------------------
    |
    | It is limit count whether ajax or select.
    |
    */
    'select_table_limit_count' => env('EXMENT_SELECT_TABLE_LIMIT_COUNT', 100),

    /*
    |--------------------------------------------------------------------------
    | SELECT TABLE MODAL SEARCH DISABLED
    |--------------------------------------------------------------------------
    |
    | It is limit count whether ajax or select.
    |
    */
    'select_table_modal_search_disabled' => env('EXMENT_SELECT_TABLE_MODAL_SEARCH_DISABLED', false),

    /*
    |--------------------------------------------------------------------------
    | CHARACTER LENGTH LIMIT COUNT
    |--------------------------------------------------------------------------
    |
    | It is character limit count for textbox or editor.
    |
    */
    'char_length_limit' => env('EXMENT_CHAR_LENGTH_LIMIT_COUNT', 63999),

    /*
    |--------------------------------------------------------------------------
    | COMMENT IMAGE MAX SIZE
    |--------------------------------------------------------------------------
    |
    | The largest image (PNG, JPEG, GIF, WebP) that can be pasted or dropped into
    | the comment box of a data, in kilobytes.
    |
    */
    'comment_image_max_size_kb' => env('EXMENT_COMMENT_IMAGE_MAX_SIZE_KB', 10240),

    /*
    |--------------------------------------------------------------------------
    | GRID_MIN_WIDTH
    |--------------------------------------------------------------------------
    |
    | set grid min width default
    |
    */
    'grid_min_width' => env('EXMENT_GRID_MIN_WIDTH', 100),

    /*
    |--------------------------------------------------------------------------
    | GRID_MAX_WIDTH
    |--------------------------------------------------------------------------
    |
    | set grid max width default
    |
    */
    'grid_max_width' => env('EXMENT_GRID_MAX_WIDTH', 300),

    /*
    |--------------------------------------------------------------------------
    | GRID PER PAGES
    |--------------------------------------------------------------------------
    |
    | Set options for grid rows count per page.
    |
    */
    'grid_per_pages' => env('EXMENT_GRID_PER_PAGES', null),

    /*
    |--------------------------------------------------------------------------
    | The groups of a summary view read at once
    |--------------------------------------------------------------------------
    |
    | A summary view reads its groups once and makes its pages from them, up to this many groups
    | (more: counted, then a page read, as before). 0 turns it off.
    |
    */
    'summary_fetch_all_max' => env('EXMENT_SUMMARY_FETCH_ALL_MAX', 10000),

    /*
    |--------------------------------------------------------------------------
    | Expart mode
    |--------------------------------------------------------------------------
    |
    | To use expart function.
    |
    */
    'expart_mode' => env('EXMENT_EXPART_MODE', false),

    /*
    |--------------------------------------------------------------------------
    | File Delete Upload Only
    |--------------------------------------------------------------------------
    |
    | Filter only file upload user only
    |
    */
    'file_delete_useronly' => env('EXMENT_FILE_DELETE_USERONLY', false),

    /*
    |--------------------------------------------------------------------------
    | File Drag & Drop form disabled
    |--------------------------------------------------------------------------
    |
    | File Drag & Drop form disabled
    |
    */
    'file_drag_drop_disabled' => env('EXMENT_FILE_DRAG_DROP_DISABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Custom Value Show Hide hidefield
    |--------------------------------------------------------------------------
    |
    | If true, hide hidden field
    |
    */
    'hide_hiddenfield' => env('EXMENT_HIDE_HIDDENFIELD', true),

    /*
    |--------------------------------------------------------------------------
    | Archive mail attachments
    |--------------------------------------------------------------------------
    |
    | Archive mail attachments to zip.
    | *KEY MISTAKE. Set double name.
    |
    */
    'archive_attachment' => env('EXMENT_ARCHIVE_MAIL_ATTACHMENT', env('ARCHIVE_MAIL_ATTACHMENT', false)),

    /*
    |--------------------------------------------------------------------------
    | Disabled user view
    |--------------------------------------------------------------------------
    |
    | Disabled user view, only system view
    |
    */
    'userview_disabled' => env('EXMENT_USER_VIEW_DISABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Disabled user dashboard
    |--------------------------------------------------------------------------
    |
    | Disabled user dashboard, only system dashboard
    |
    */
    'userdashboard_disabled' => env('EXMENT_USER_DASHBOARD_DISABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Show edit page when row click
    |--------------------------------------------------------------------------
    |
    | Show edit page when grid-row selected
    |
    */
    'gridrow_select_edit' => env('EXMENT_GRIDROW_SELECT_EDIT', false),

    /*
    |--------------------------------------------------------------------------
    | Disabled show detail or edit page when row click
    |--------------------------------------------------------------------------
    |
    | Disabled Show detail page when grid-row selected
    |
    */
    'gridrow_select_disabled' => env('EXMENT_GRIDROW_SELECT_DISABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Show copy button on customvalue grid page
    |--------------------------------------------------------------------------
    |
    | Show copy button on customvalue grid page
    |
    */
    'gridrow_show_copy_button' => env('EXMENT_GRIDROW_SHOW_COPY_BUTTON', false),

    /*
    |--------------------------------------------------------------------------
    | Screen design
    |--------------------------------------------------------------------------
    |
    | Which screen design is used: "modern" or "classic".
    | "modern" loads the stylesheet vendor/exment/css/modern.css on top of
    | the theme; "classic" is the look Exment had before.
    |
    | Not set (default): the "Screen design" item on the system setting page
    | decides. Its default is "modern".
    | "modern" / "classic": the server decides. The value here wins over the
    | system setting, and the system setting page shows it read-only.
    |
    */
    'ui_design' => env('EXMENT_UI_DESIGN'),

    /*
    |--------------------------------------------------------------------------
    | Site theme (ISS03011)
    |--------------------------------------------------------------------------
    |
    | With the feature "site_theme", the theme of the screens of the site. Not set (default): the
    | theme chosen on Appearance decides ("standard", the look of Exment as it is, at first). Set:
    | the server decides, and Appearance shows it read-only. A theme is a plugin of the type "theme", or a folder of
    | site_theme_paths (name => folder with theme.json, views/ and assets/).
    |
    */
    'site_theme' => env('EXMENT_SITE_THEME'),
    'site_theme_paths' => [],

    /*
    |--------------------------------------------------------------------------
    | Disabled ip filter
    |--------------------------------------------------------------------------
    |
    | Disabled ip address filter
    |
    */
    'ip_filter_disabled' => env('EXMENT_DISABLE_IP_FILTER', false),

    /*
    |--------------------------------------------------------------------------
    | Impoer row max count
    |--------------------------------------------------------------------------
    |
    | Impoer row max count
    |
    */
    'import_max_row_count' => env('EXMENT_IMPORT_MAX_ROW_COUNT', 5000),

    /*
    |--------------------------------------------------------------------------
    | Disabled import & export csv
    |--------------------------------------------------------------------------
    |
    | Disabled import & export csv
    |
    */
    'export_import_export_disabled_csv' => env('EXMENT_IMPORT_EXPORT_DISABLED_CSV', false),

    /*
    |--------------------------------------------------------------------------
    | Disabled import & export excel
    |--------------------------------------------------------------------------
    |
    | Disabled import & export excel
    |
    */
    'export_import_export_disabled_excel' => env('EXMENT_IMPORT_EXPORT_DISABLED_EXCEL', false),

    /*
    |--------------------------------------------------------------------------
    | Disabled import
    |--------------------------------------------------------------------------
    |
    | Disabled import mode
    |
    */
    'import_disabled' => env('EXMENT_IMPORT_DISABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Disabled export mode
    |--------------------------------------------------------------------------
    |
    | Disabled export mode
    |
    */
    'export_disabled' => env('EXMENT_EXPORT_DISABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Disabled export view mode
    |--------------------------------------------------------------------------
    |
    | Disabled export view mode
    |
    */
    'export_view_disabled' => env('EXMENT_EXPORT_VIEW_DISABLED', false),

    /*
    |--------------------------------------------------------------------------
    | export bom csv
    |--------------------------------------------------------------------------
    |
    | Export csv appending BOM
    |
    */
    'export_append_csv_bom' => env('EXMENT_EXPORT_APPEND_CSV_BOM', false),

    /*
    |--------------------------------------------------------------------------
    | export library
    |--------------------------------------------------------------------------
    |
    | export data library, default is PHP SPREAT SHEET
    |
    */
    'export_library' => env('EXMENT_EXPORT_LIBRARY'),

    /*
    |--------------------------------------------------------------------------
    | export batch size
    |--------------------------------------------------------------------------
    |
    | The rows of an export of all data are read and written this many at a time
    | (by their ids, without OFFSET), so a large table is exported with flat memory.
    | 0: the previous way (pages of 100 with OFFSET, every row kept until the file is written).
    |
    */
    'export_batch_size' => env('EXMENT_EXPORT_BATCH_SIZE', 1000),

    /*
    |--------------------------------------------------------------------------
    | export csv native
    |--------------------------------------------------------------------------
    |
    | The CSV export written batch by batch writes its lines itself, without a
    | sheet of PhpSpreadsheet: the same bytes, faster. false: PhpSpreadsheet,
    | as before. The xlsx export always uses PhpSpreadsheet.
    |
    */
    'export_csv_native' => env('EXMENT_EXPORT_CSV_NATIVE', true),

    /*
    |--------------------------------------------------------------------------
    | export xlsx fast autosize
    |--------------------------------------------------------------------------
    |
    | The widths of the auto-sized columns of the xlsx export are worked out once
    | for each text of a style, not once for each cell: the same widths, faster.
    | false: PhpSpreadsheet works them out cell by cell, as before.
    |
    */
    'export_xlsx_fast_autosize' => env('EXMENT_EXPORT_XLSX_FAST_AUTOSIZE', true),

    /*
    |--------------------------------------------------------------------------
    | export xlsx max cells
    |--------------------------------------------------------------------------
    |
    | An export in the Excel format (xlsx) is made in memory (PhpSpreadsheet), so a very
    | large one can stop on the memory limit of PHP. When the rows x the columns of the
    | data are more than this, it is not started, and the user is told to use CSV (which
    | is written a batch of rows at a time) or to narrow the rows.
    | Not set: from the memory limit of PHP, 2,200 cells for each MB (memory_limit 1G:
    | 2,252,800 cells). That is more than can be made, whatever the data: only an export
    | that is sure to stop is refused. What a site can export depends on its data; with
    | memory_limit 1G about 1,500,000 cells of numbers and choices (32,000 rows x 47
    | columns), or 650,000 cells of texts of 200 characters. An export that stops on the
    | memory limit all the same (the user is told to use CSV): raise memory_limit, or set a
    | smaller number here so that it is not started. No memory limit: no limit. A number: that many cells.
    | 0: no limit. More than 1,048,576 rows (the most a sheet of Excel holds) are never
    | exported as xlsx.
    |
    */
    'export_xlsx_max_cells' => env('EXMENT_EXPORT_XLSX_MAX_CELLS'),

    /*
    |--------------------------------------------------------------------------
    | import library
    |--------------------------------------------------------------------------
    |
    | import data library, default is SPOUT
    |
    */
    'import_library' => env('EXMENT_IMPORT_LIBRARY'),

    /*
    |--------------------------------------------------------------------------
    | Select relation linkage disabled
    |--------------------------------------------------------------------------
    |
    | Disable select relation linkage
    | "related linkage": When selecting a value, change the choices of other list. It's for 1:n relation.
    |
    */
    'select_relation_linkage_disabled' => env('SELECT_RELATION_LINKAGE_DISABLED', false),

    /*
    |--------------------------------------------------------------------------
    | SystemUpdateDisplayDisabled
    |--------------------------------------------------------------------------
    |
    | IF true, disabled system update on display.
    |
    */
    'system_update_display_disabled' => env('EXMENT_SYSTEM_UPDATE_DISPLAY_DISABLED', false),


    /*
    |--------------------------------------------------------------------------
    | Textarea html space to tag
    |--------------------------------------------------------------------------
    |
    | When showing html if textarea, space to tag.
    |
    */
    'textarea_space_tag' => env('EXMENT_TEXTAREA_SPACE_TAG', true),

    /*
    |--------------------------------------------------------------------------
    | API default get data count
    |--------------------------------------------------------------------------
    |
    | get data count (custom_table, custom_value, custom_column...)
    | *KEY MISTAKE. Set double name.
    |
    */
    'api_default_data_count' => env('EXMENT_API_DEFAULT_DATA_COUNT', env('API_DEFAULT_DATA_COUNT', 20)),

    /*
    |--------------------------------------------------------------------------
    | API max get data count
    |--------------------------------------------------------------------------
    |
    | get data count (custom_table, custom_value, custom_column...)
    |
    */
    'api_max_data_count' => env('EXMENT_API_MAX_DATA_COUNT', 100),

    /*
    |--------------------------------------------------------------------------
    | API max create count
    |--------------------------------------------------------------------------
    |
    | max length create data
    |
    */
    'api_max_create_count' => env('EXMENT_API_MAX_CREATE_COUNT', 100),

    /*
    |--------------------------------------------------------------------------
    | API max delete count
    |--------------------------------------------------------------------------
    |
    | max length delete data
    |
    */
    'api_max_delete_count' => env('EXMENT_API_MAX_DELETE_COUNT', 100),

    /*
    |--------------------------------------------------------------------------
    | API append label
    |--------------------------------------------------------------------------
    |
    | Whether appending label column
    |
    */
    'api_append_label' => env('EXMENT_API_APPEND_LABEL', false),

    /*
    |--------------------------------------------------------------------------
    | Custom Column Index Enabled count
    |--------------------------------------------------------------------------
    |
    | Custom Column Index Enabled count
    |
    */
    'column_index_enabled_count' => env('EXMENT_COLUMN_INDEX_ENABLED_COUNT', 20),

    /*
    |--------------------------------------------------------------------------
    | Hybrid storage: automatic index budget
    |--------------------------------------------------------------------------
    |
    | Total number of secondary indexes a converted (physical) table may have, counting every
    | index the schema reports (index columns, system, manual and automatic indexes). Automatic
    | indexes are created only while the table is below this budget and the engine limit.
    | No default (null, decided: no number is chosen for every site): while unset, the columns with
    | index_enabled (the only columns a view can sort by) still get their indexes after the cutover,
    | and the columns that the views only filter, summarize or group by get none.
    | Set a number to have those indexed too (each index costs space and write time).
    | The claim timeout (seconds) after which an unfinished index claim is considered abandoned.
    |
    */
    'storage_auto_index_budget' => env('EXMENT_STORAGE_AUTO_INDEX_BUDGET', null),
    'storage_auto_index_claim_timeout' => env('EXMENT_STORAGE_AUTO_INDEX_CLAIM_TIMEOUT', 3600),
    // SQL Server editions without ONLINE index builds (Standard/Express...): automatic indexes are
    // refused unless this is true - an offline build blocks the table (maintenance window only).
    'storage_auto_index_sqlsrv_allow_offline' => env('EXMENT_STORAGE_AUTO_INDEX_SQLSRV_ALLOW_OFFLINE', false),
    // Columns with few values (ISS00064; StorageAutoIndexer::applyCardinality). Estimated from the first `sample`
    // rows when the indexes are planned: few values = at least `min_rows` non-empty values and
    // distinct / non-empty < `ratio`. Mode 'composite': such a column gets an index on (column, id) when
    // the search index is on (the only columns a view can sort by), none when a view only filters / summarizes / groups by it;
    // 'skip': none unless a view sorts by it; 'off': no estimate, an index on the column alone (as before).
    // Not set (default): by the database - 'skip' on MariaDB, 'composite' on MySQL and SQL Server
    // (StorageAutoIndexer::defaultLowCardinalityMode(); 1,000,000 rows, "=" on a user column: MariaDB 835 ms with
    // (column, id), 882 ms with the plain index, 354 ms without; MySQL 0.4-0.5 s with any of them). The value set
    // here (env) is used on every database.
    // On a converted table the generated index columns of the search index (column_<suuid>, what the filters of
    // select and other string columns read) get their index rebuilt as (column_<suuid>, id) after the automatic
    // indexes (MySQL 8+, MariaDB 10.5+; same name, one ALTER); 'off' leaves them on the column alone too.
    'storage_auto_index_low_cardinality' => env('EXMENT_STORAGE_AUTO_INDEX_LOW_CARDINALITY', null),
    'storage_auto_index_low_cardinality_ratio' => env('EXMENT_STORAGE_AUTO_INDEX_LOW_CARDINALITY_RATIO', 0.01),
    'storage_auto_index_low_cardinality_sample' => env('EXMENT_STORAGE_AUTO_INDEX_LOW_CARDINALITY_SAMPLE', 10000),
    'storage_auto_index_low_cardinality_min_rows' => env('EXMENT_STORAGE_AUTO_INDEX_LOW_CARDINALITY_MIN_ROWS', 1000),
    // Fresh optimizer statistics of a converted table (StorageStatistics): ANALYZE TABLE (MariaDB: with the
    // histograms of the indexed typed columns, then of the indexed generated index columns) / UPDATE STATISTICS
    // after the cutover and after its last index.
    'storage_analyze_after_conversion' => env('EXMENT_STORAGE_ANALYZE_AFTER_CONVERSION', true),

    /*
    |--------------------------------------------------------------------------
    | Hybrid storage: lock wait of a schema change
    |--------------------------------------------------------------------------
    |
    | ALTER TABLE (add or drop a column, create an index) waits for the metadata lock of its table, and every query
    | that comes after it waits behind it. While a long query or an open transaction holds the table, the table
    | stops - for as long as the server's wait (1 day to 1 year on MySQL / MariaDB, no limit on SQL Server).
    | A schema change of a converted table waits at most this many seconds for the lock (0: the server's value),
    | and is tried again after a pause up to the number of attempts, then refused with "try again later".
    | While one try waits, the other users of the table wait behind it: short tries (1 s) keep their wait short,
    | more tries keep the administrator's whole wait about the same (1 s x 8, 1 s apart: about 15 s).
    |
    */
    'storage_ddl_lock_wait_seconds' => env('EXMENT_STORAGE_DDL_LOCK_WAIT_SECONDS', 1),
    'storage_ddl_lock_attempts' => env('EXMENT_STORAGE_DDL_LOCK_ATTEMPTS', 8),
    'storage_ddl_lock_pause_ms' => env('EXMENT_STORAGE_DDL_LOCK_PAUSE_MS', 1000),

    /*
    |--------------------------------------------------------------------------
    | Hybrid storage: the server switch of the typed columns
    |--------------------------------------------------------------------------
    |
    | The server administrator's switch. Not set (the default): on MySQL and MariaDB the feature
    | "Typed columns (storage conversion)" is decided in Feature management (off until a system administrator
    | turns it on; a new site, and a site updated to 8.0, get it on once: Services\Storage\StorageDefaults).
    | On SQL Server and the other databases it stays off unless this is true. false: the typed columns are
    | stopped on this server (not listed in Feature management, every new table JSON, nothing written by the
    | install or the update). A SaaS sets false for its tenants.
    | A queue worker keeps the .env it was started with: after changing this, restart the queue workers
    | (php artisan queue:restart). A step run by a worker started before says so on the conversion page.
    |
    */
    'storage_conversion_enabled' => env('EXMENT_STORAGE_CONVERSION_ENABLED'),

    /*
    |--------------------------------------------------------------------------
    | Hybrid storage: the queue of the conversion jobs
    |--------------------------------------------------------------------------
    |
    | The steps of the conversion (prepare the typed columns, backfill, verify, cleanup, indexes) and the
    | drop of a typed column run on this queue, not on the default queue, so that they do not wait behind
    | the notification jobs. Run a worker for it, e.g.:
    |   php artisan queue:work --queue=exment-storage,default
    | Empty: the default queue of the connection. With QUEUE_CONNECTION=sync the queue is not used.
    | storage_queue_wait_minutes: after this many minutes without a worker taking a step (or without
    | progress of a running step) the conversion page shows a hint.
    |
    */
    'storage_queue' => env('EXMENT_STORAGE_QUEUE', 'exment-storage'),
    'storage_queue_wait_minutes' => env('EXMENT_STORAGE_QUEUE_WAIT_MINUTES', 5),

    /*
    |--------------------------------------------------------------------------
    | Hybrid storage: the storage of new tables
    |--------------------------------------------------------------------------
    |
    | json or column. With column, a table created from now on (the table screen and its copy, a template,
    | a pack, Studio, MCP) stores its single-valued columns in ordinary (typed) columns.
    | Not set (the default): the system settings decide it (System settings > the storage of new tables;
    | json until it is chosen there, column on a new site and a site updated to 8.0 on MySQL / MariaDB:
    | Services\Storage\StorageDefaults). Set here, it wins and the page only shows it.
    | It takes effect only while the typed columns are on (storage_conversion_enabled above and the
    | feature in Feature management); otherwise new tables are JSON. Existing tables never change.
    | A new table that would exceed a limit of the database (columns, row size) is created as JSON,
    | and the administrator is told.
    |
    */
    'storage_new_table_mode' => env('EXMENT_STORAGE_NEW_TABLE_MODE'),

    /*
    |--------------------------------------------------------------------------
    | Seconds after which a long process looks at the states of the tables again
    |--------------------------------------------------------------------------
    |
    | A script, a job or an export that runs while a table is converted follows the conversion after this time. The
    | conversion waits 2 seconds more than this before it takes a form of the rows away. 0: never (not recommended).
    |
    | storage_switch_wait_seconds: how long a command or the jobs of a conversion wait for a long process that writes to the
    | table (an import in one transaction, for example). After that the step ends with a message and can be started again.
    |
    */
    'storage_look_seconds' => env('EXMENT_STORAGE_LOOK_SECONDS'),
    'storage_switch_wait_seconds' => env('EXMENT_STORAGE_SWITCH_WAIT_SECONDS', 600),

    /*
    |--------------------------------------------------------------------------
    | Hybrid storage: rows whose JSON has no copy of a single-valued column
    |--------------------------------------------------------------------------
    |
    | Off (the default): nothing changes. On: on a table that reads its typed columns, a single-valued
    | column whose key is missing from the JSON `value` of a row is read from its typed column (and
    | value_original) also where the row as it was loaded is used: the values a save keeps when a form
    | does not send them, the encrypted values a form leaves empty, the old value of a revision, and the
    | check of a row changed outside Exment (a missing key is no copy, not a change). The writes are not
    | changed: the JSON copy is still written. For the tables whose JSON keeps only the multi-valued
    | columns (being prepared); a row that has its JSON copy reads the same either way.
    |
    */
    'storage_shadowless_read' => env('EXMENT_STORAGE_SHADOWLESS_READ', false),

    /*
    |--------------------------------------------------------------------------
    | Hybrid storage: text columns on the typed columns (D-6, not decided yet)
    |--------------------------------------------------------------------------
    |
    | On (the default; MySQL / MariaDB only): a table with typed columns reads its text columns (text,
    | select, email, file...) from the typed column, with the result of the JSON side
    | (Services\Storage\PhysicalTextSearch): a column with the search index compares with the collation of
    | its index column, one without it as binary (COLLATE utf8mb4_bin); a new typed text column is created
    | with that collation, and gets an index (mediumtext: its first 255 characters). A table converted
    | before keeps the JSON side for its indexed text columns until `php artisan
    | exment:storage-text-collation` changes the collation of its typed text columns.
    | Off (EXMENT_STORAGE_TEXT_ON_PCOL=false): as before 8.0 GA - the text columns are read from the JSON
    | side, and a typed text column is created with the default collation of the table.
    |
    */
    'storage_text_on_pcol' => env('EXMENT_STORAGE_TEXT_ON_PCOL', true),

    /*
    |--------------------------------------------------------------------------
    | Hybrid storage: a text cell whose JSON is null (D-3)
    |--------------------------------------------------------------------------
    |
    | Only with storage_text_on_pcol on. Off (the default): a text cell whose JSON value is null (only a
    | row written from outside Exment has one: every screen, the API and the import remove the key) is
    | NULL in its typed column - "empty", not in "not equal", sorted first. The JSON side reads it as the
    | text 'null'. On: the typed column holds the text 'null' (and value_original keeps the null), so the
    | results are those of the JSON side; `php artisan exment:storage-text-collation` writes the rows
    | written before.
    |
    */
    'storage_json_null_as_text' => env('EXMENT_STORAGE_JSON_NULL_AS_TEXT', false),

    /*
    |--------------------------------------------------------------------------
    | Hybrid storage: rows saved in the old form while a table was converted
    |--------------------------------------------------------------------------
    |
    | On (the default): after a table was converted (or converted back), Exment looks for rows that a save
    | begun before wrote in the old form, and writes them in the new one: right after, 10 minutes, an hour,
    | a day and 7 days later, and at each update. Off: they are shown with their values all the same, but
    | searches and sorts do not find them until they are saved.
    |
    */
    'storage_late_rows' => env('EXMENT_STORAGE_LATE_ROWS', true),

    /*
    |--------------------------------------------------------------------------
    | Hybrid storage: value->column in the queries of plugins
    |--------------------------------------------------------------------------
    |
    | On (the default): a query on a table without the JSON copy that names a single-valued column by its JSON
    | path (where('value->code', ...), orderBy, select, update(['value->code' => ...]), as the plugins written
    | for Exment 7 do) reads and writes the typed column of it, with the answers of a JSON table. Off: the
    | query goes to the database as it is written, and finds no value there. Only to look into a problem.
    | The other tables are the same either way.
    |
    */
    'storage_value_path' => env('EXMENT_STORAGE_VALUE_PATH', true),

    /*
    |--------------------------------------------------------------------------
    | Hybrid storage: new tables without the JSON copy (physical only)
    |--------------------------------------------------------------------------
    |
    | On (the default of 8.0): a table created in typed columns from now on (the table screen, a template,
    | a pack, Studio, MCP) keeps its single-valued columns in their typed
    | columns and value_original only: no JSON copy is ever written (state cleaned). The tables a plugin
    | creates do so only when its config.json says "storage_physical_only_ready": true (otherwise they keep
    | the copy). The tables Exment itself makes (the system tables: users, organizations, mail templates,
    | ...; the tables of its system template at the install and the update, such as information) always
    | keep the copy.
    | MySQL / MariaDB only (SQL Server keeps the copy). Off: a table created in typed columns
    | keeps the JSON copy of every column (state physical_read), as before. Existing tables never change.
    |
    */
    'storage_physical_only' => env('EXMENT_STORAGE_PHYSICAL_ONLY', true),

    /*
    |--------------------------------------------------------------------------
    | Hybrid storage: no empty index columns (MySQL / MariaDB)
    |--------------------------------------------------------------------------
    |
    | On (the default): a table without the JSON copy gets no generated index column (column_<suuid>, 2,306 of the
    | 65,535 bytes a row may have) that would be empty in every row; its typed column has the index. Off: it gets one for
    | each column with the search index. It counts for a column made from now on; both forms work side by side in one
    | table, with the same answers. Only to look into a problem.
    |
    */
    'storage_no_index_column' => env('EXMENT_STORAGE_NO_INDEX_COLUMN', true),

    /*
    | Tests only (APP_ENV testing or local): every custom table the tests create - the test data, the tables
    | of each test, with "all" the system tables of the install - is made in typed columns without the JSON copy
    | (cleaned) on MySQL / MariaDB, to find what still reads the JSON copy. 1: the tables other than the system
    | tables; all: the system tables too. Never set it on a site.
    */
    'test_force_physical_only' => env('EXMENT_TEST_FORCE_PHYSICAL_ONLY', false),

    /*
    |--------------------------------------------------------------------------
    | 7-zip path(for Windows)
    |--------------------------------------------------------------------------
    |
    | path to 7-zip program.
    |
    */
    '7zip_dir' => env('EXMENT_7ZIP_DIR', 'C:\\Program Files\\7-Zip'),

    /*
    |--------------------------------------------------------------------------
    | File download inline
    |--------------------------------------------------------------------------
    |
    | The extensions of the files shown in the page, not downloaded ("png,jpg,pdf,txt"). Pictures, pdf,
    | text, sound and video only, each sent with one fixed type of its extension. Any other extension,
    | and svg, html and xml, are always downloaded, also when they are written here.
    |
    */
    'file_download_inline_extensions' => env('EXMENT_FILE_DOWNLOAD_INLINE_EXTENSIONS', ''),

    /*
    |--------------------------------------------------------------------------
    | Delete force custom value
    |--------------------------------------------------------------------------
    |
    | Custom value delete always force
    */
    'delete_force_custom_value' => env('EXMENT_DELETE_FORCE_CUSTOM_VALUE', false),

    /*
    |--------------------------------------------------------------------------
    | The archive of the deleted data deleted for good (ISS00147)
    |--------------------------------------------------------------------------
    | exment:trash-purge deletes for good the deleted data older than the days of its table
    | (the table setting), after writing it to deleted_archives and copying its files.
    | keep_days: the days an archive is kept (0: kept forever).
    | disk: the disk of the copied files (empty: the disk of the attachments), folder: the folder in it.
    */
    'deleted_archive_keep_days' => env('EXMENT_DELETED_ARCHIVE_KEEP_DAYS', 365),
    'deleted_archive_disk' => env('EXMENT_DELETED_ARCHIVE_DISK'),
    'deleted_archive_folder' => env('EXMENT_DELETED_ARCHIVE_FOLDER', 'archives/deleted'),

    /*
    |--------------------------------------------------------------------------
    | Document upload max count one request
    |--------------------------------------------------------------------------
    |
    */
    'document_upload_max_count' => env('EXMENT_DOCUMENT_UPLOAD_MAX_COUNT', 5),

    /*
    |--------------------------------------------------------------------------
    | Older versions kept of an attachment
    |--------------------------------------------------------------------------
    |
    | When an attachment is replaced, the file it had is kept as an older
    | version. At most this many older versions are kept per attachment (the
    | oldest are deleted, files too). 0 keeps none.
    |
    */
    'document_version_limit' => env('EXMENT_DOCUMENT_VERSION_LIMIT', 10),

    /*
    |--------------------------------------------------------------------------
    | Data sync: the values sent from Exment, kept for the days
    |--------------------------------------------------------------------------
    |
    | What a record sent to a service had (shown, secrets masked) is kept on its link and in the
    | log of the run, to show what changed the next time. After these days it is removed (the
    | names of the fields stay in the log). 0 keeps none: only a hash tells what changed.
    |
    */
    'sync_export_values_days' => env('EXMENT_SYNC_EXPORT_VALUES_DAYS', 30),

    /*
    |--------------------------------------------------------------------------
    | Disabled show datalist table button for all user
    |--------------------------------------------------------------------------
    |
    | Disabled show datalist table button for all user
    |
    */
    'datalist_table_button_disabled' => env('EXMENT_TABLE_BUTTON_DISABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Disabled show table setting button except admin user
    |--------------------------------------------------------------------------
    |
    | Disabled show table setting button except admin user
    |
    */
    'datalist_table_button_disabled_user' => env('EXMENT_TABLE_BUTTON_DISABLED_USER', false),

    /*
    |--------------------------------------------------------------------------
    | Disabled show view button for all user
    |--------------------------------------------------------------------------
    |
    | Disabled show view button for all user
    |
    */
    'datalist_view_button_disabled' => env('EXMENT_VIEW_BUTTON_DISABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Disabled show view button except admin user
    |--------------------------------------------------------------------------
    |
    | Disabled show view button except admin user
    |
    */
    'datalist_view_button_disabled_user' => env('EXMENT_VIEW_BUTTON_DISABLED_USER', false),

    /*
    |--------------------------------------------------------------------------
    | html allowed tags(for HTML Purifier)
    |--------------------------------------------------------------------------
    |
    | html allowed tag list. Use default settings if not set
    |
    */
    'html_allowed' => env('EXMENT_HTML_ALLOWED', null),

    /*
    |--------------------------------------------------------------------------
    | html allowed tag attributes(for HTML Purifier)
    |--------------------------------------------------------------------------
    |
    | html allowed tag atrtribute list. Use default settings if not set
    |
    */
    'html_allowed_attributes' => env('EXMENT_HTML_ALLOWED_ATTRIBUTES', null),

    /*
    |--------------------------------------------------------------------------
    | css allowed tag properties(for HTML Purifier)
    |--------------------------------------------------------------------------
    |
    | css allowed tag properties list. Use default settings if not set
    |
    */
    'css_allowed_properties' => env('EXMENT_CSS_ALLOWED_PROPERTIES', null),

    /*
    |--------------------------------------------------------------------------
    | html allowed tags(for TinyMCE)
    |--------------------------------------------------------------------------
    |
    | html allowed tag list. Use default settings if not set
    |
    */
    'html_allowed_editor' => env('EXMENT_HTML_ALLOWED_EDITOR', null),

    /*
    |--------------------------------------------------------------------------
    | diable upload images
    |--------------------------------------------------------------------------
    |
    | disable paste image
    |
    */
    'diable_upload_images_editor' => env('EXMENT_DIABLE_UPLOAD_IMAGES_EDITOR', false),


    /*
    |--------------------------------------------------------------------------
    | The three layers of the screens: the prefixes of their URLs (ISS03105)
    |--------------------------------------------------------------------------
    |
    | public: the pages before the login. Empty: none.
    | app: the screens after the login, ADMIN_ROUTE_PREFIX (config/admin.php) as before.
    | manage: the settings. Not set (or empty): computed from the app prefix, so that a
    | site keeps its rule without writing .env: "admin" -> "admin/manage", none -> "manage".
    | Up to two segments ("admin/manage").
    |
    | Only the values are decided for now (Services\Site\RoutePrefixes): no URL of a site
    | changes. The lines of .env.example:
    |
    | # 公開サイト（ログインの前）の URL の頭。空なら付けない（例：p → https://example.com/p/contact）
    | EXMENT_PUBLIC_ROUTE_PREFIX=
    | # 業務の画面（ログインのあと）の URL の頭。新しいサイトの既定は app（空なら付けない）
    | ADMIN_ROUTE_PREFIX=app
    | # 管理の画面の URL の頭。新しいサイトの既定は admin（例：manage → https://example.com/manage/system）
    | # 書かないときは、業務の画面の頭が admin なら admin/manage、空なら manage
    | EXMENT_MANAGE_ROUTE_PREFIX=admin
    | # API・OAuth の URL の頭。書かないときは業務の画面と同じ（今のサイト）。空なら /api
    | EXMENT_API_ROUTE_PREFIX=
    |
    | api: the API, OAuth, MCP and the API of the plugins. Not in .env at all (null): the app
    | prefix, as before. Empty: none (/api, /oauth); the setup of a new site writes it empty.
    |
    */
    'public_route_prefix' => env('EXMENT_PUBLIC_ROUTE_PREFIX', ''),
    'manage_route_prefix' => env('EXMENT_MANAGE_ROUTE_PREFIX'),
    'api_route_prefix' => env('EXMENT_API_ROUTE_PREFIX'),

    /*
    |--------------------------------------------------------------------------
    | Public form route prefix
    |--------------------------------------------------------------------------
    |
    | Publicform Route Prefix. The public forms answer at "/<this>/{key}" as before. While the
    | feature "public_site" is used, they answer under the public prefix too, and the URLs shown
    | are those: "/<EXMENT_PUBLIC_ROUTE_PREFIX>/forms/{key}" ("/forms/{key}" without a public
    | prefix). A site that set its own word here keeps it there: "/<public prefix>/<this>/{key}"
    | (ISS03105, Services\Site\PublicFormPaths).
    |
    */
    'publicform_route_prefix' => env('EXMENT_PUBLICFORM_ROUTE_PREFIX', 'publicform'),

    /*
    |--------------------------------------------------------------------------
    | Public form api route prefix
    |--------------------------------------------------------------------------
    |
    | Publicform api Route Prefix
    |
    */
    'publicformapi_route_prefix' => env('EXMENT_PUBLICFORMAPI_ROUTE_PREFIX', 'publicformapi'),

    /*
    |--------------------------------------------------------------------------
    | Public form disable footer label
    |--------------------------------------------------------------------------
    |
    */
    'disable_publicform_use_footer_label' => env('EXMENT_DISABLE_PUBLICFORM_USE_FOOTER_LABEL', false),

    /*
    |--------------------------------------------------------------------------
    | PUBLICFORM URLPARAM SUUID
    |--------------------------------------------------------------------------
    |
    | Use suuid when getting the value of select table from a URL parameter.
    |
    */
    'publicform_urlparam_suuid' => env('EXMENT_PUBLICFORM_URLPARAM_SUUID', false),

    /*
    |--------------------------------------------------------------------------
    | Google reCAPTCHA v3 score threshold
    |--------------------------------------------------------------------------
    |
    | reCAPTCHA v3 does not ask the visitor anything: it returns a score from
    | 0.0 (almost certainly a bot) to 1.0 (almost certainly a human), and this
    | is the value below which a submission is rejected. 0.5 is Google's own
    | recommended starting point. Raise it if spam still gets through, lower it
    | if real visitors are being blocked. Only used when the system settings
    | screen selects v3; v2 answers pass or fail and ignores this.
    | Values outside 0..1 are ignored and 0.5 is used instead.
    |
    */
    'recaptcha_v3_score_threshold' => env('EXMENT_RECAPTCHA_V3_SCORE_THRESHOLD', 0.5),

    /*
    |--------------------------------------------------------------------------
    | Google reCAPTCHA skip ips
    |--------------------------------------------------------------------------
    |
    | Ip addresses that are never asked to pass reCAPTCHA, e.g. an office
    | address used for testing the public form. Leave empty in production: an
    | entry here disables the check completely for that address.
    |
    */
    'recaptcha_skip_ips' => [],

    /*
    |--------------------------------------------------------------------------
    | Show disable field readonly
    |--------------------------------------------------------------------------
    |
    */
    'disable_show_field_readonly' => env('EXMENT_DISABLE_SHOW_FIELD_READONLY', false),

    /*
    |--------------------------------------------------------------------------
    | Show disable field readonly
    |--------------------------------------------------------------------------
    |
    */
    'disable_show_field_viewonly' => env('EXMENT_DISABLE_SHOW_FIELD_VIEWONLY', false),



    /*
    |--------------------------------------------------------------------------
    | Reverse Proxy IPs
    |--------------------------------------------------------------------------
    |
    | Set trust proxy IPs.
    | *This config doesn't want to copy backup restore, so set key is ADMIN_, not EXMENT_.*
    */
    'trust_proxy_ips' => env('ADMIN_TRUST_PROXY_IPS', null),

    /*
    |--------------------------------------------------------------------------
    | Reverse Proxy headers
    |--------------------------------------------------------------------------
    |
    | Set trust proxy headers. set as Request::{name}.
    | *This config doesn't want to copy backup restore, so set key is ADMIN_, not EXMENT_.*
    */
    'trust_proxy_headers' => env('ADMIN_TRUST_PROXY_HEADERS', null),

    /*
    |--------------------------------------------------------------------------
    | Client certificates of the API keys of the users
    |--------------------------------------------------------------------------
    |
    | The header in which the front server (nginx, ALB) gives the client certificate it checked:
    | its sha256 fingerprint, or the certificate (PEM, URL-encoded, as X-Amzn-Mtls-Clientcert).
    | It is read only from a trusted proxy (ADMIN_TRUST_PROXY_IPS). The front server MUST always
    | set (overwrite) this header, empty when it did not check a certificate: Exment cannot tell a
    | header the proxy wrote from one the client sent through it. With ADMIN_TRUST_PROXY_IPS=*
    | every request counts as from the proxy, so only use it when nothing reaches Exment directly.
    | ADMIN_API_KEY_REQUIRE_CLIENT_CERT=true: no API key works without a client certificate.
    | *Not copied by a backup restore: the keys are ADMIN_.*
    */
    'api_client_cert_header' => env('ADMIN_API_CLIENT_CERT_HEADER', null),
    'api_key_require_client_cert' => env('ADMIN_API_KEY_REQUIRE_CLIENT_CERT', false),

    /*
    | The API keys of the users: the most days of a key (at most 365), of a key made by a login of
    | SSO (shorter: Exment does not hear when the IdP stops the user), and the keys a user has at once.
    */
    'api_key_max_days' => env('EXMENT_API_KEY_MAX_DAYS', 365),

    /*
    |--------------------------------------------------------------------------
    | Guests: how many at most (a plan of the SaaS)
    |--------------------------------------------------------------------------
    |
    | The guests are not counted as users. At most as many guests as users by default, or the
    | number the administrators set; never more than this (null: no plan).
    |
    */
    'guest_max' => env('EXMENT_GUEST_MAX', null),
    'api_key_max_days_sso' => env('EXMENT_API_KEY_MAX_DAYS_SSO', 30),
    'api_key_max_per_user' => env('EXMENT_API_KEY_MAX_PER_USER', 10),

    /*
    | How often the use of a key (when, from where, how many times) is written on the key: at
    | most once in this many seconds a key. The uses in between are counted in the cache and
    | written with the next write; the pages of the keys show them already. 0 (default): every
    | call, as always.
    | Only for a cache in memory (Redis, Memcached) and many calls: with the cache in files it is
    | not faster (measured), and the uses not written yet are lost when the cache is emptied
    | (cache:clear, a deploy), so the count is then about, not exact.
    */
    'api_key_touch_seconds' => env('EXMENT_API_KEY_TOUCH_SECONDS', 0),

    /*
    |--------------------------------------------------------------------------
    | The features of the AI
    |--------------------------------------------------------------------------
    |
    | ai_enable: false hides the features of the category "ai" (MCP, the log of MCP) on Feature
    | management and keeps them off (what was set is kept). On by default: an Exment site has
    | them as before. A SaaS can set EXMENT_AI_ENABLE=false for tenants without the AI.
    */
    'ai_enable' => env('EXMENT_AI_ENABLE', true),

    /*
    |--------------------------------------------------------------------------
    | The masking of the texts given to an AI (Services\Ai\AiMasking)
    |--------------------------------------------------------------------------
    |
    | What is masked is set by the system administrator (the masking screen, admin/ai_masking);
    | these settings of the operator are added to it:
    | terms: words to mask, comma-separated or JSON {"word":"TYPE"}.
    | labels: JSON {"顧客番号":"CUSTOMER_ID"}; the value written after the label is masked.
    | patterns: JSON {"EMPLOYEE_ID":"/EMP-\\d{6}/"} (regexes with their delimiters).
    | keep_region: an address keeps its prefecture and municipality; only the rest is masked.
    */
    'ai_masking_extra' => [
        'terms' => env('EXMENT_AI_MASKING_TERMS'),
        'labels' => env('EXMENT_AI_MASKING_LABELS'),
        'patterns' => env('EXMENT_AI_MASKING_PATTERNS'),
        'keep_region' => env('EXMENT_AI_MASKING_KEEP_REGION', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | MCP server (api/mcp)
    |--------------------------------------------------------------------------
    |
    | The most records one tool call returns (at most 100), and the calls a user makes per minute.
    */
    'mcp_max_rows' => env('EXMENT_MCP_MAX_ROWS', 50),
    'mcp_calls_per_minute' => env('EXMENT_MCP_CALLS_PER_MINUTE', 60),

    /*
    | The longest a search_data call reads records, in seconds: then it answers with what it has
    | and next_cursor to read on. 0: no limit (the time of PHP only).
    */
    'mcp_search_seconds' => env('EXMENT_MCP_SEARCH_SECONDS', 0),

    /*
    |--------------------------------------------------------------------------
    | AI agents (ISS03067)
    |--------------------------------------------------------------------------
    |
    | An AI does a part of the work of a step of a workflow (or of a plugin): it reads the data and
    | writes a draft in the columns chosen; people check it. Off until the feature "AI agents" is
    | turned on in Feature management.
    |
    | provider: anthropic (the Messages API, with the package anthropic-ai/sdk: composer require
    |   anthropic-ai/sdk), openai (OpenAI and the APIs of the same form: Ollama, vLLM, LM Studio;
    |   base_url as http://host:11434/v1) or gemini (Google). Not set: the one chosen on the screen.
    |   openai and gemini need no package (the HTTP client of Laravel); their models and what each
    |   can do (read images, read PDFs, call tools) are saved on the screen.
    | model: the model of the runs; effort: low, medium, high, xhigh, max ('' : the default of the model)
    | fallbacks: other models (names with commas, as claude-sonnet-5-5) tried in their order only
    |   when the service of the model is not available: overloaded (529), a server error (5xx), too
    |   many requests (429), no answer in time, not reached; after the retries of max_retries.
    |   '' (the default): none. When the model declines (refusal), no other model is asked: the run
    |   is kept as failed (refused) and the work goes back to a person.
    | anthropic.api_key: the key, on the server first (here, or EXMENT_AI_ANTHROPIC_API_KEY in the
    |   secrets service of EXMENT_SECRETS_PROVIDER); else the key saved on the screen (encrypted)
    | the limits of one run: timeout (seconds of one call), max_retries (of the package, for a busy
    |   service), max_input_tokens (all the turns together), max_output_tokens (one answer),
    |   max_tool_calls, max_cost_per_run (US dollars, 0: none); monthly_cost_limit: of the site
    |   (US dollars, 0: none), for every use of AI by the server (the AI workers, AI-OCR, the
    |   chatbot). Not set: 30 (Services\Ai\AiCostLimits::DEFAULT_MONTHLY_LIMIT). The screen
    |   (BYO AI: guard) is taken over .env for monthly_cost_limit, max_cost_per_run and
    |   max_output_tokens.
    | keep_full_text: keep the text sent to the AI and its answer with the run (off: the personal data
    |   of the rows is not kept twice), for keep_full_text_days days
    | prices: US dollars per million tokens, to count the cost of a run (change them when the prices
    |   change; a model not here: its cost is not counted). cache_read / cache_write: the prompt
    |   read from its cache or written to it (not given: a tenth of the input, 1.25 times the input).
    |   The prices of OpenAI and Gemini are those of their price pages on the day written there: an
    |   estimate (the standard price of a short request), not the bill of the provider.
    | vision_models: the models that read images and PDFs (AI-OCR, ISS03119): only these can be
    |   chosen for AI-OCR, and a model not here is never given a document. Names with commas in
    |   EXMENT_AI_VISION_MODELS replace the list. The features of AI (AI-OCR, the chatbot) call the AI
    |   as the runs do (the provider, its key, timeout, max_retries and the limits above).
    */
    'ai_agent' => [
        // not set: the provider chosen on the screen (BYO AI: the guard page), else anthropic
        'provider' => env('EXMENT_AI_AGENT_PROVIDER'),
        'model' => env('EXMENT_AI_AGENT_MODEL', 'claude-opus-5-5'),
        'effort' => env('EXMENT_AI_AGENT_EFFORT', 'medium'),
        'fallbacks' => env('EXMENT_AI_AGENT_FALLBACKS', ''),
        'anthropic' => [
            'api_key' => env('EXMENT_AI_ANTHROPIC_API_KEY'),
            'base_url' => env('EXMENT_AI_ANTHROPIC_BASE_URL'),
        ],
        // OpenAI (ChatGPT) and the APIs of the same form (Ollama, vLLM, LM Studio...): the key may be
        // empty for another base URL (a local LLM); model: the model of the AI workers (else the
        // screen); models: what the models of OpenAI can do until the screen saves a list
        'openai' => [
            'api_key' => env('EXMENT_AI_OPENAI_API_KEY'),
            'base_url' => env('EXMENT_AI_OPENAI_BASE_URL'),
            'model' => env('EXMENT_AI_OPENAI_MODEL'),
            'models' => [
                'gpt-6.3-astra' => ['documents' => true, 'pdf' => true, 'tools' => true],
                'gpt-6.2-sol' => ['documents' => true, 'pdf' => true, 'tools' => true],
                'gpt-6.1-terra' => ['documents' => true, 'pdf' => true, 'tools' => true],
                'gpt-6-luna' => ['documents' => true, 'pdf' => true, 'tools' => true],
            ],
        ],
        // Gemini (Google), the Generative Language API
        'gemini' => [
            'api_key' => env('EXMENT_AI_GEMINI_API_KEY'),
            'base_url' => env('EXMENT_AI_GEMINI_BASE_URL'),
            'model' => env('EXMENT_AI_GEMINI_MODEL'),
            'models' => [
                'gemini-3.8-flash' => ['documents' => true, 'pdf' => true, 'tools' => true],
                'gemini-3.6-flash' => ['documents' => true, 'pdf' => true, 'tools' => true],
                'gemini-3.5-flash-lite' => ['documents' => true, 'pdf' => true, 'tools' => true],
                'gemini-3.1-pro-preview' => ['documents' => true, 'pdf' => true, 'tools' => true],
            ],
        ],
        'timeout' => env('EXMENT_AI_AGENT_TIMEOUT', 120),
        'max_retries' => env('EXMENT_AI_AGENT_MAX_RETRIES', 2),
        // the base URLs of the providers (set on the screen) may be localhost and the private ranges
        // (a local LLM, as Ollama); false on a server shared by many sites (a SaaS).
        // true, 1, on, yes: allowed; false, 0, off, no, empty: refused; the line not written: allowed
        'allow_private_base_url' => env('EXMENT_AI_ALLOW_PRIVATE_BASE_URL', true),
        // the wait before a retry of openai and gemini (milliseconds, longer at each retry)
        'retry_wait_ms' => env('EXMENT_AI_AGENT_RETRY_WAIT_MS', 1000),
        'max_input_tokens' => env('EXMENT_AI_AGENT_MAX_INPUT_TOKENS', 50000),
        'max_output_tokens' => env('EXMENT_AI_AGENT_MAX_OUTPUT_TOKENS', 16000),
        'max_tool_calls' => env('EXMENT_AI_AGENT_MAX_TOOL_CALLS', 10),
        'max_cost_per_run' => env('EXMENT_AI_AGENT_MAX_COST_PER_RUN', 1.0),
        // not set (null): the screen, else 30 US dollars (AiCostLimits); 0: no limit
        'monthly_cost_limit' => env('EXMENT_AI_AGENT_MONTHLY_COST_LIMIT'),
        'keep_full_text' => env('EXMENT_AI_AGENT_KEEP_FULL_TEXT', false),
        'keep_full_text_days' => env('EXMENT_AI_AGENT_KEEP_FULL_TEXT_DAYS', 30),
        'prices' => [
            'claude-opus-5-5' => ['input' => 4.00, 'output' => 20.00, 'cache_read' => 0.20, 'cache_write' => 5.00],
            'claude-sonnet-5-5' => ['input' => 2.00, 'output' => 10.00, 'cache_read' => 0.10, 'cache_write' => 2.50],
            'claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50],
            // other models (as fallbacks, for a service not available)
            'claude-opus-5' => ['input' => 5.00, 'output' => 25.00],
            'claude-opus-4-8' => ['input' => 5.00, 'output' => 25.00],
            'claude-sonnet-5' => ['input' => 2.00, 'output' => 10.00],
            // OpenAI: the standard prices of https://developers.openai.com/api/docs/pricing, read on
            // 2026-12-15 (requests up to 272K input tokens; longer ones cost more there). cache_read:
            // the cached input. Check the page and change them when the prices change.
            'gpt-6.3-astra' => ['input' => 8.00, 'output' => 40.00, 'cache_read' => 0.40],
            'gpt-6.2-sol' => ['input' => 2.00, 'output' => 10.00, 'cache_read' => 0.10],
            'gpt-6.1-terra' => ['input' => 1.00, 'output' => 5.00, 'cache_read' => 0.05],
            'gpt-6-luna' => ['input' => 0.10, 'output' => 0.50, 'cache_read' => 0.01],
            // Gemini: the standard prices of the paid tier of https://ai.google.dev/gemini-api/docs/pricing,
            // read on 2026-12-15 (the output with the thinking tokens; cache_read: context caching,
            // its storage per hour is not counted). gemini-3.8-flash and gemini-3.6-flash: the prices
            // from 2027-01-01 (until 2026-12-31 the page says half of them: 0.75, 3.75, 0.075).
            // gemini-3.1-pro-preview: prompts up to 200k tokens (longer ones: 4.00, 18.00, 0.40).
            'gemini-3.8-flash' => ['input' => 1.50, 'output' => 7.50, 'cache_read' => 0.15],
            'gemini-3.6-flash' => ['input' => 1.50, 'output' => 7.50, 'cache_read' => 0.15],
            'gemini-3.5-flash-lite' => ['input' => 0.30, 'output' => 2.50, 'cache_read' => 0.03],
            'gemini-3.1-pro-preview' => ['input' => 2.00, 'output' => 12.00, 'cache_read' => 0.20],
        ],
        // the models that read images and PDFs (the Messages API of Anthropic: every Claude model here does)
        'vision_models' => env('EXMENT_AI_VISION_MODELS')
            ? array_values(array_filter(array_map('trim', explode(',', strval(env('EXMENT_AI_VISION_MODELS'))))))
            : ['claude-opus-5-5', 'claude-sonnet-5-5', 'claude-haiku-5-5', 'claude-opus-5', 'claude-opus-4-8', 'claude-sonnet-5'],
    ],

    /*
    | The Content-Type of the API checked strictly (ISS02915 #5): a POST, PUT or PATCH to api/* and
    | api/mcp is application/json, or multipart/form-data on the paths below (below the prefix of
    | the API); else 415 (code 114). Off by default.
    */
    'api_strict_content_type' => env('EXMENT_API_STRICT_CONTENT_TYPE', false),
    'api_strict_content_type_multipart' => ['document/*'],

    /*
    | When the notifications of a saved record are made (ISS02906): queue (by the queue worker),
    | after_response (after the answer is sent, in the same process) or sync (while the save waits,
    | as before 7.3). Not set: queue when QUEUE_CONNECTION is not sync, else after_response in a
    | request and sync in a command.
    */
    'notify_mode' => env('EXMENT_NOTIFY_MODE', 'auto'),

    /*
    |--------------------------------------------------------------------------
    | Show Select field with group option
    |--------------------------------------------------------------------------
    |
    | Show Select field with group option
    |
    */
    'form_column_option_group' => env('EXMENT_FORM_COLUMN_OPTION_GROUP', false),


    /*
    |--------------------------------------------------------------------------
    | Workflow show id
    |--------------------------------------------------------------------------
    |
    | If true, show wofkflow's id.
    |
    */
    'show_workflow_id' => env('EXMENT_SHOW_WORKFLOW_ID', false),

    /*
    |--------------------------------------------------------------------------
    | Specifies that the select box of role_group should be sorted by order column
    |--------------------------------------------------------------------------
    |
    | If true, sort select box of organizations by default view.
    |
    */
    'sort_org_by_default_view' => env('EXMENT_SORT_ORG_BY_DEFAULT_VIEW', false),

    /*
    |--------------------------------------------------------------------------
    | Specifies that the select box of role_group should be sorted by order column
    |--------------------------------------------------------------------------
    |
    | If true, sort select box of role_group by order column.
    |
    */
    'sort_role_group_by_order' => env('EXMENT_SORT_ROLE_GROUP_BY_ORDER', false),

    /*
    |--------------------------------------------------------------------------
    | class type of default show page
    |--------------------------------------------------------------------------
    |
    | set class for container of default show page.
    | 1. only option boxes(default).
    | 2. only show form.
    | 3. both option boxes and show form.
    |
    */
    'show_page_class_type' => env('EXMENT_SHOW_PAGE_CLASS_TYPE', 1),

    /*
    |--------------------------------------------------------------------------
    | Maximum length of strings to display in the grid
    |--------------------------------------------------------------------------
    |
    */
    'grid_mat_length' => env('EXMENT_GRID_MAX_LENGTH', 50),

    /*
    |--------------------------------------------------------------------------
    | Specify custom view sorting options
    |--------------------------------------------------------------------------
    |
    | 0(default):view_type > view_kind_type > id.
    | 1:view_type > view_kind_type > order.
    | 2:view_type > order.
    |
    */
    'sort_custom_view_options' => env('EXMENT_SORT_CUSTOM_VIEW_OPTIONS', 0),

    /*
    |--------------------------------------------------------------------------
    | Maintain default view with freeword search for each table
    |--------------------------------------------------------------------------
    |
    */
    'search_keep_default_view' => env('EXMENT_SEARCH_KEEP_DEFAULT_VIEW', false),

    /*
    |--------------------------------------------------------------------------
    | Default english text for qr code button
    |--------------------------------------------------------------------------
    |
    */
    'text_qr_button_en' => env('EXMENT_TEXT_QR_BUTTON_EN', '2D barcode'),

    /*
    |--------------------------------------------------------------------------
    | Default japanese text for qr code button
    |--------------------------------------------------------------------------
    |
    */
    'text_qr_button_ja' => env('EXMENT_TEXT_QR_BUTTON_JA', '二次元バーコード'),

    /*
    |--------------------------------------------------------------------------
    | show import export button on role group view
    |--------------------------------------------------------------------------
    |
    */
    'role_group_import_export' => env('ROLE_GROUP_IMPORT_EXPORT', false),

    /*
    |--------------------------------------------------------------------------
    | Notify webhook: deny private networks
    |--------------------------------------------------------------------------
    |
    | Slack / Teams webhooks are never sent to the server itself or to the
    | link-local range. With true, private networks (10/8, 172.16/12,
    | 192.168/16, fc00::/7) are refused too, as on a shared service.
    |
    */
    'notify_webhook_deny_private' => env('EXMENT_NOTIFY_WEBHOOK_DENY_PRIVATE', false),

    // hosts webhooks may be sent to although the address is refused above
    // (comma separated), e.g. "localhost,chat.internal"
    'notify_webhook_allow_hosts' => env('EXMENT_NOTIFY_WEBHOOK_ALLOW_HOSTS', ''),

    // the seconds between the tries of a JSON webhook (ISS02912) when there is no queue worker
    // (QUEUE_CONNECTION=sync); a worker waits 60 and 300 seconds (JsonWebhookJob::$backoff)
    'notify_webhook_retry_seconds' => [1, 2],

    // LINE WORKS API 2.0 (ISS00114, Services\LineWorks): the addresses (the test environment of
    // a region may differ)
    'lineworks' => [
        'auth_url' => env('EXMENT_LINEWORKS_AUTH_URL', 'https://auth.worksmobile.com/oauth2/v2.0/token'),
        'api_url' => env('EXMENT_LINEWORKS_API_URL', 'https://www.worksapis.com/v1.0'),
    ],

    // the postal code, the corporate number and the invoice registration number (Services\Lookup):
    // the addresses of the official services, the time to wait for them, and the size of the data
    'lookup' => [
        // Japan Post: the postal code data (KEN_ALL, Shift_JIS) and the data of the offices (JIGYOSYO)
        'postal_ken_all_url' => env('EXMENT_LOOKUP_POSTAL_KEN_ALL_URL', 'https://www.post.japanpost.jp/service/search/zipcode/download/kogaki/zip/ken_all.zip'),
        'postal_office_url' => env('EXMENT_LOOKUP_POSTAL_OFFICE_URL', 'https://www.post.japanpost.jp/service/search/zipcode/download/office/zip/jigyosyo.zip'),
        // a download smaller than this many rows is not imported (the whole data has about 120,000)
        'postal_min_rows' => env('EXMENT_LOOKUP_POSTAL_MIN_ROWS', 100000),
        // the largest zip downloaded, and the largest CSV in it (bytes)
        'postal_max_download_bytes' => env('EXMENT_LOOKUP_POSTAL_MAX_DOWNLOAD_BYTES', 30 * 1024 * 1024),
        'postal_max_csv_bytes' => env('EXMENT_LOOKUP_POSTAL_MAX_CSV_BYTES', 80 * 1024 * 1024),
        'download_timeout' => env('EXMENT_LOOKUP_DOWNLOAD_TIMEOUT', 120),
        // Japan Post "postal code and digital address API" (needs a registration)
        'japanpost_api_url' => env('EXMENT_LOOKUP_JAPANPOST_API_URL', 'https://api.da.pf.japanpost.jp/api/v2'),
        // National Tax Agency: the corporate number Web-API (version 4) and the invoice Web-API (version 1)
        'houjin_api_url' => env('EXMENT_LOOKUP_HOUJIN_API_URL', 'https://api.houjin-bangou.nta.go.jp/4'),
        'invoice_api_url' => env('EXMENT_LOOKUP_INVOICE_API_URL', 'https://web-api.invoice-kohyo.nta.go.jp/1'),
        // the seconds to wait for an answer of an API at input time
        'timeout' => env('EXMENT_LOOKUP_TIMEOUT', 8),
        // the seconds an answer of an API is kept
        'cache_seconds' => env('EXMENT_LOOKUP_CACHE_SECONDS', 86400),
        // the searches of a user a minute
        'per_minute' => env('EXMENT_LOOKUP_PER_MINUTE', 30),
    ],

    // Chatwork API v2 (Services\Chatwork): the address. Without a queue worker
    // (QUEUE_CONNECTION=sync) the page waits for the message, so it is kept short: the seconds
    // for a request (sync_timeout; a worker has 15), and the seconds at most to wait when Chatwork
    // answers 429 (too many requests; a longer limit is not waited for, and the bell tells). A
    // worker waits until the time Chatwork tells.
    'chatwork' => [
        'api_url' => env('EXMENT_CHATWORK_API_URL', 'https://api.chatwork.com/v2'),
        'sync_timeout' => env('EXMENT_CHATWORK_SYNC_TIMEOUT', 5),
        'sync_max_wait' => env('EXMENT_CHATWORK_SYNC_MAX_WAIT', 3),
    ],

    /*
    |--------------------------------------------------------------------------
    | X-Frame-Options of the admin pages
    |--------------------------------------------------------------------------
    |
    | SAMEORIGIN: other sites may not show the admin pages in a frame.
    | DENY: no frame at all. Empty: the header is not sent.
    | (Public forms do not get it, so they can be embedded.)
    |
    */
    'x_frame_options' => env('EXMENT_X_FRAME_OPTIONS', 'SAMEORIGIN'),
    /*
    |--------------------------------------------------------------------------
    | Unavailable user view ( for tables )
    |--------------------------------------------------------------------------
    |
    | Even if 'userview_disabled' is false
    */
    'userview_unavailable_table' => env('EXMENT_USERVIEW_UNAVAILABLE_TABLE', ''),

    /*
    |--------------------------------------------------------------------------
    | Default english text for SCAN code button
    |--------------------------------------------------------------------------
    |
    */
    'text_scan_button_en' => env('EXMENT_TEXT_SCAN_BUTTON_EN', '2D barcode／JANcode'),

    /*
    |--------------------------------------------------------------------------
    | Default japanese text for SCAN code button
    |--------------------------------------------------------------------------
    |
    */
    'text_scan_button_ja' => env('EXMENT_TEXT_SCAN_BUTTON_JA', '二次元／JANバーコード'),

    /*
    |--------------------------------------------------------------------------
    | allow the deletion of attachments even when deletion from form is restricted.
    |--------------------------------------------------------------------------
    |
    */
    'allow_delete_attachment' => env('EXMENT_ALLOW_DELETE_ATTACHMENT', false),

    /*
    |--------------------------------------------------------------------------
    | API rate limit per minute
    |--------------------------------------------------------------------------
    | api_max_rate_limit: the requests (points) per minute of the API. When it is set here
    |   (.env), it is used and the system setting is not (sites set up before keep theirs).
    |   Empty: the system setting "API rate limit (per minute)", else 60 (ApiRateRaises::base).
    | api_max_rate_limit_setting: whether system administrators may change it on the page of
    |   the system settings. A SaaS turns it off (a raise of one tenant reaches the shared
    |   server); api_max_rate_limit_ceiling below also caps the value of the page.
    */
    'api_max_rate_limit' => env('EXMENT_API_MAX_RATE_LIMIT'),
    'api_max_rate_limit_setting' => env('EXMENT_API_MAX_RATE_LIMIT_SETTING', true),

    /*
    |--------------------------------------------------------------------------
    | Temporary raises of the API rate limit (ISS00442)
    |--------------------------------------------------------------------------
    | The page "API rate limit raises" (the feature api_rate_raise, admin settings → API):
    | a system administrator lets a user or an API client make more requests per minute
    | until a time, for an import or a move of data.
    | api_max_rate_limit_ceiling: the most requests per minute a raise may give (a SaaS sets
    |   it for its tenants). Empty: no ceiling (on premises).
    | api_rate_raise_max_hours: the longest a raise may last, in hours (default 24).
    */
    'api_max_rate_limit_ceiling' => env('EXMENT_API_MAX_RATE_LIMIT_CEILING'),
    'api_rate_raise_max_hours' => env('EXMENT_API_RATE_RAISE_MAX_HOURS', 24),

    /*
    |--------------------------------------------------------------------------
    | The rate limit in points (ISS02885 #5, Services\ApiCost)
    |--------------------------------------------------------------------------
    | A heavy call counts more than a light one: a list of records 1 + 1 for every 50 rows,
    | a search 1 more, a view list 2 + 1 for every 50 rows, children / parents 1 more each,
    | total=0 1 less; MCP search_data 1 + 1 for every 50 rows of its limit, q 1 more. The
    | limits per minute (api_max_rate_limit, its raises, mcp_calls_per_minute) are read as
    | points.
    | false (default): every call is 1, as before. true: in points. log: limited as before,
    |   the points counted beside, and a client over the limit in points is logged.
    */
    'api_rate_cost' => env('EXMENT_API_RATE_COST', false),

    /*
    | The keys APP_KEY had before (ISS00152): still read while the values move to the new one
    | (exment:app-key). "base64:...,base64:..." Set in app.previous_keys when the config of the
    | application has none (the config/app.php of an Exment site before Laravel 11 has no such line).
    */
    'app_previous_keys' => env('APP_PREVIOUS_KEYS', ''),
    // a backup the server took itself (a snapshot of the database: a SaaS), confirmed at this time
    // ("2026-12-01 10:00"): exment:app-key migrate goes on without a backup of Exment for 7 days
    'app_key_external_backup_confirmed_at' => env('EXMENT_APPKEY_EXTERNAL_BACKUP_CONFIRMED_AT', ''),

    /*
    |--------------------------------------------------------------------------
    | The keys of the encrypted columns (ISS00148, Services\Encryption\DataKeys)
    |--------------------------------------------------------------------------
    | "id:key" pairs, the key 32 bytes in base64, the first one encrypting:
    |   DATA_ENCRYPTION_KEYS="k2:...,k1:..."   (php artisan exment:data-key generate)
    | Not APP_KEY, and not named EXMENT_*: a backup keeps those, and a backup alone must not
    | read the encrypted values. Keep a copy of the keys in a safe place: a value whose key is
    | lost cannot be read again.
    */
    'data_encryption_keys' => env('DATA_ENCRYPTION_KEYS', ''),

    /*
    |--------------------------------------------------------------------------
    | Where the keys of the encrypted columns come from (ISS02929, Encryption\KeyProviders)
    |--------------------------------------------------------------------------
    | env (default): DATA_ENCRYPTION_KEYS above, as before.
    | aws_kms: EXMENT_DATA_KEY_WRAPPED="k2:<base64 CiphertextBlob>,k1:..." (data keys wrapped by
    |   the KMS key EXMENT_DATA_KEY_KMS_KEY_ID; exment:data-key generate makes one), opened with
    |   kms:Decrypt by the role of the server; the encryption context has app, key_id and
    |   EXMENT_DATA_KEY_CONTEXT as "site" (the tenant on SaaS). The AWS SDK: composer require
    |   aws/aws-sdk-php.
    | aws_secrets_manager: the secret EXMENT_DATA_KEY_SECRET_ID holds "k2:...,k1:..." (or
    |   {"keys": "..."}).
    | vault: EXMENT_DATA_KEY_WRAPPED="k2:vault:v1:...", opened with the Transit key
    |   EXMENT_DATA_KEY_VAULT_KEY of EXMENT_DATA_KEY_VAULT_ADDR; the token DATA_KEY_VAULT_TOKEN, or
    |   AppRole (EXMENT_DATA_KEY_VAULT_ROLE_ID, DATA_KEY_VAULT_SECRET_ID). The token and the secret
    |   id are not named EXMENT_*, so a backup does not keep them.
    | The keys read are kept in memory only (the request; APCu, encrypted with APP_KEY, for
    | data_key_cache_seconds when APCu is there).
    */
    'data_key_provider' => env('EXMENT_DATA_KEY_PROVIDER', 'env'),
    'data_key_wrapped' => env('EXMENT_DATA_KEY_WRAPPED', ''),
    'data_key_context' => env('EXMENT_DATA_KEY_CONTEXT', ''),
    'data_key_kms_key_id' => env('EXMENT_DATA_KEY_KMS_KEY_ID', ''),
    'data_key_aws_region' => env('EXMENT_DATA_KEY_AWS_REGION', env('AWS_DEFAULT_REGION', '')),
    'data_key_secret_id' => env('EXMENT_DATA_KEY_SECRET_ID', ''),
    'data_key_vault_addr' => env('EXMENT_DATA_KEY_VAULT_ADDR', ''),
    'data_key_vault_mount' => env('EXMENT_DATA_KEY_VAULT_MOUNT', 'transit'),
    'data_key_vault_key' => env('EXMENT_DATA_KEY_VAULT_KEY', ''),
    'data_key_vault_namespace' => env('EXMENT_DATA_KEY_VAULT_NAMESPACE', ''),
    'data_key_vault_role_id' => env('EXMENT_DATA_KEY_VAULT_ROLE_ID', ''),
    'data_key_vault_token' => env('DATA_KEY_VAULT_TOKEN', ''),
    'data_key_vault_secret_id' => env('DATA_KEY_VAULT_SECRET_ID', ''),
    'data_key_cache_seconds' => env('EXMENT_DATA_KEY_CACHE_SECONDS', 300),

    /*
    |--------------------------------------------------------------------------
    | The secrets of the server from a service (ISS00152)
    |--------------------------------------------------------------------------
    |
    | provider: env (the default: .env), aws_secrets_manager (one secret, a JSON object
    | {"DB_PASSWORD": "...", "MAIL_PASSWORD": "..."}; the role of the server), vault (a KV version 2
    | secret). Read when Exment starts; each name found sets its settings (Encryption\ServerSecrets
    | ::map: DB_PASSWORD, MAIL_PASSWORD, REDIS_PASSWORD, DATA_ENCRYPTION_KEYS, EXMENT_LOG_INTEGRITY_KEYS,
    | AWS_SECRET_ACCESS_KEY; more with EXMENT_SECRETS_MAP="NAME:config.key,..." in .env, or map:
    | ['NAME' => ['config.key']]). Not reached: as .env says.
    | The token of Vault is SECRETS_VAULT_TOKEN (not EXMENT_: a backup does not keep it).
    |
    */
    'secrets' => [
        'provider' => env('EXMENT_SECRETS_PROVIDER', 'env'),
        'secret_id' => env('EXMENT_SECRETS_ID', ''),
        'aws_region' => env('EXMENT_SECRETS_AWS_REGION', env('AWS_DEFAULT_REGION', '')),
        'vault_addr' => env('EXMENT_SECRETS_VAULT_ADDR', ''),
        'vault_mount' => env('EXMENT_SECRETS_VAULT_MOUNT', 'secret'),
        'vault_path' => env('EXMENT_SECRETS_VAULT_PATH', ''),
        'vault_namespace' => env('EXMENT_SECRETS_VAULT_NAMESPACE', ''),
        'vault_token' => env('SECRETS_VAULT_TOKEN', ''),
        'cache_seconds' => env('EXMENT_SECRETS_CACHE_SECONDS', 300),
        'map' => [],
        // more names in .env, without changing this file: "NAME:config.key,NAME2:config.key2"
        // (a name twice for two settings)
        'map_env' => env('EXMENT_SECRETS_MAP', ''),
    ],

    // exment:update converts the values of the encrypted columns that are not in the encrypted form yet (a part of the
    // rows at a time; about 15 s for 1,000,000 rows with 1,000,000 entries of history). false: not in the update; "php artisan exment:encrypt-column --all" does it at a quiet time
    'update_encrypts_plain_values' => env('EXMENT_UPDATE_ENCRYPTS_PLAIN_VALUES', true),

    // the seconds a value shown with the "show" button stays shown before it is masked again
    'encrypted_reveal_seconds' => env('EXMENT_ENCRYPTED_REVEAL_SECONDS', 30),

    /*
    |--------------------------------------------------------------------------
    | The files of the application log (ISS02839)
    |--------------------------------------------------------------------------
    | The mode of a new file of the application log (octal): 0640, the owner writes, its group
    | reads, nobody else. A server whose cron runs as another user than the web server and
    | writes the same file needs 0660.
    */
    'log_file_permission' => env('EXMENT_LOG_FILE_PERMISSION', '0640'),

    /*
    |--------------------------------------------------------------------------
    | How the records of the logs are written (ISS02903)
    |--------------------------------------------------------------------------
    | The operation log, the logins and the last use of an API key, without making the response
    | wait. "after_response" (the default): after the response is sent. "queue": by the queue
    | (QUEUE_CONNECTION other than sync; without one, after_response). "sync": at once, as before.
    | A record that cannot be written is kept in storage/logs/exment-log-fallback.log.
    */
    'log_write_mode' => env('EXMENT_LOG_WRITE_MODE', 'after_response'),

    /*
    |--------------------------------------------------------------------------
    | The database of the logs, their size (ISS02905)
    |--------------------------------------------------------------------------
    | log_db_connection: a connection of config/database.php for the log tables (login_logs,
    | permission_change_logs, browser_logs, data_access_logs, data_access_daily), so that the logs
    | do not fill the database of the data. Empty: the default connection. A site that has the
    | tables already: php artisan exment:log-db --copy after setting it.
    | log_size_warn_mb: a warning on the log management page and in the security check when all
    | the logs (tables, files, archives) are larger. 0: no warning.
    */
    'log_db_connection' => env('EXMENT_LOG_DB_CONNECTION'),
    'log_size_warn_mb' => env('EXMENT_LOG_SIZE_WARN_MB', 1024),

    /*
    |--------------------------------------------------------------------------
    | The chain of the logs and the copies sent out (ISS00150, stage 2)
    |--------------------------------------------------------------------------
    |
    | log_integrity_keys: the keys of the HMAC of the chain (not APP_KEY), "id:base64key", several
    | with commas: the first makes the new entries, the others are kept to check the old ones (a
    | key 32 bytes or longer: php -r "echo 'k1:'.base64_encode(random_bytes(32));"). Without a key,
    | no chain is made. Never shown nor written in a log.
    | log_forward: where each row sealed is also sent, out of the reach of the site: none, syslog
    | (the server's; or a syslog server over UDP with HOST and PORT), file (PATH). Only here, on
    | the server: no page of the site can change it (a SaaS keeps these keys from its tenants).
    */
    'log_integrity_keys' => env('EXMENT_LOG_INTEGRITY_KEYS', ''),
    'log_forward' => [
        'driver' => env('EXMENT_LOG_FORWARD_DRIVER', 'none'),
        'host' => env('EXMENT_LOG_FORWARD_HOST', ''),
        'port' => env('EXMENT_LOG_FORWARD_PORT', 514),
        'path' => env('EXMENT_LOG_FORWARD_PATH', ''),
    ],

    /*
    |--------------------------------------------------------------------------
    | Mask targets for the operation log
    |--------------------------------------------------------------------------
    |
    | Request keys and url segments replaced with "***" when writing the
    | operation log (admin_operation_log). Add or remove a mask target here,
    | without touching the source.
    |
    | WHEN UPGRADING: re-check this block. config/exment.php is published once
    | per install and "exment:update" does not refresh it. What an install's
    | own "operation_log" block does not have is filled in from this file
    | (Services\ConfigDefaults: a "mask_columns_by_uri" pattern added by a later
    | Exment release reaches that install), but a list the install has wins as a
    | whole: names added to "mask_columns" and entries added to
    | "mask_path_prefixes" by a later release do NOT reach that install.
    |
    | Because of that, the credentials that authenticate a user or a session
    | (password / password_confirmation / current_password / _token /
    | verify_code / access_token / refresh_token) are not listed below at all:
    | they are owned by requiredHideColumns() in
    | Exceedone\Exment\Middleware\LogOperation and stay masked on every install
    | whatever this file says. Every other mask target - including the
    | auth/reset url - is owned by this file, and lives in exactly one place.
    |
    */
    'operation_log' => [

        /*
         * Keys masked on EVERY screen. Only names that are sensitive wherever
         * they appear belong here: a name listed here is masked even when it is
         * a business column of a user-defined table. Keys that are credentials
         * only on a specific screen go to "mask_columns_by_uri" instead.
         *
         * The session credentials (password / password_confirmation /
         * current_password / _token / token / verify_code / access_token /
         * refresh_token) are NOT repeated here: they are owned by
         * LogOperation::requiredHideColumns() and always masked. Do not add them
         * back - a name in both places could be edited here and look disabled
         * while the class keeps masking it.
         */
        'mask_columns' => [
            // SSO (OAuth / SAML) secrets
            'oauth_client_id',
            'oauth_client_secret',
            'saml_sp_privatekey',
            // System config secrets (admin/system): reCAPTCHA secret, SMTP password
            'recaptcha_secret_key',
            'system_mail_password',
            // Meilisearch API key (admin/system)
            'meili_key',
            // LINE Messaging API channel credentials (admin/system?advanced=1)
            'system_line_channel_token',
            'system_line_channel_secret',
            // the address of the Teams workflow (ISS02863)
            'system_teams_workflow_url',
            'system_teams_workflow_url_new',
            // the application of the mail with OAuth 2.0 (ISS02913)
            'system_mail_oauth_client_secret',
            // Plugin DB connection password
            'custom_password',
            // Plugin CRUD page auth (key / id+password)
            'crud_auth_key',
            'crud_auth_password',
        ],

        /*
         * "uri pattern below the admin prefix" => keys masked only when the
         * request path matches ("*" is a wildcard, Str::is). Use this for names
         * that are credentials on one screen but plain business data elsewhere,
         * which therefore must not go into "mask_columns".
         *
         * In a config/exment.php of the site, a pattern that is not written gets
         * the keys of the package (a pattern added by a later version is masked
         * on the site too). To stop masking on a pattern, write it with an empty
         * list ('oauth/*' => []).
         */
        'mask_columns_by_uri' => [
            // the answer of Google when the mailbox is connected (ISS02913): the code is a credential
            'mail_oauth_setting/*' => ['code', 'state'],
            // API client setting screens (admin/api_setting*). "id" IS the oauth
            // client_id and "secret" the client secret (posted by the edit form /
            // grid filter). "client_api_key" is the real api key, posted nested as
            // client_api_key[key] only by this form's save. None may be masked
            // globally - a business table can legitimately own id/secret columns.
            'api_setting*' => ['id', 'secret', 'client_api_key'],
            // OAuth token endpoints (admin/oauth/*): client_id / client_secret /
            // api_key are posted as credentials here (grant_type: api_key /
            // client_credentials / password). They are plain business data on
            // user-defined tables, so they are masked only on this URI.
            'oauth/*' => ['client_id', 'api_key', 'client_secret'],
            // Password reset form (admin/auth/reset/{token}) posts the raw reset
            // token back as a hidden field named "token" (see auth/reset.blade.php
            // and ResetPasswordController::rules()). "token" is far too generic to
            // mask globally - a user-defined table may well own a "token" column -
            // and this is the only screen that posts it as a credential.
            'auth/reset*' => ['token'],
            // The masking of the texts given to an AI (admin/ai_masking): the words, labels and patterns
            // are what a site does not want an AI to see, so they are not kept in the logs either.
            'ai_masking' => ['terms', 'labels', 'patterns'],
        ],

        /*
         * "uri prefix below the admin prefix" => whether to keep the first 8
         * characters of the path segment that follows it. Use true for record
         * ids, so the record can still be traced (the prefix is kept only when
         * the segment is longer than 12 characters, e.g. a uuid), and false for
         * bearer credentials, which are masked whole.
         *
         * This list is the only source: nothing here is hard-coded as a fallback,
         * so removing an entry really does stop masking that url (the list of a
         * config/exment.php of the site replaces this one as a whole: an entry
         * added here by a later version must be added there by hand).
         */
        'mask_path_prefixes' => [
            'api_setting' => true,
            // Passport client management API: oauth/clients/{client_id}
            'oauth/clients' => true,
            // Password reset url: auth/reset/{token}. Both GET (mail link) and
            // POST (reset form action) carry the raw token in the path, and that
            // route group includes admin.log, so the token reaches the logged
            // path. It is a bearer credential, hence false: masked whole, with no
            // traceability prefix kept. DO NOT remove or set to true.
            'auth/reset' => false,
        ],
    ],

    'line' => [
        'channel_access_token' => env('LINE_CHANNEL_ACCESS_TOKEN'),
        'channel_secret'       => env('LINE_CHANNEL_SECRET'),
        'oa_basic_id'          => env('LINE_OA_BASIC_ID'),
        'api_base'             => env('LINE_API_BASE', 'https://api.line.me'),
        'timeout'              => env('LINE_HTTP_TIMEOUT', 10),
        'dedupe_minutes'       => env('LINE_DEDUPE_MINUTES', 0),
        'link_code_ttl_minutes'      => env('LINE_LINK_CODE_TTL_MINUTES', 10),
        'link_max_attempts'          => env('LINE_LINK_MAX_ATTEMPTS', 5),
        'link_attempt_decay_minutes' => env('LINE_LINK_ATTEMPT_DECAY_MINUTES', 10),
    ],

    'safety_check' => [
        'feed_url'   => env('EXMENT_SAFETY_CHECK_FEED_URL', 'https://api.p2pquake.net/v2/history'),
        'feed_limit' => env('EXMENT_SAFETY_CHECK_FEED_LIMIT', 10),
        // how often the earthquake feed is watched, in minutes: 1, 5, 10 or 15 (default 5).
        // 5 is enough for a safety check after a quake, and lets "schedule:run" go every 5 minutes.
        'watch_interval' => env('EXMENT_SAFETY_CHECK_WATCH_INTERVAL', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduled jobs (ISS02832)
    |--------------------------------------------------------------------------
    | The page "Scheduled jobs" (the feature scheduled_jobs) keeps the runs of each job.
    | keep_runs: how many of the last runs of each job are kept (default 20).
    | alert_failures: a job whose last runs failed this many times in a row is shown red,
    |   and the system administrators are told once (the bell and a mail) (default 3).
    */
    'scheduled_jobs' => [
        'keep_runs' => env('EXMENT_SCHEDULED_JOBS_KEEP_RUNS', 20),
        'alert_failures' => env('EXMENT_SCHEDULED_JOBS_ALERT_FAILURES', 3),
    ],

    /*
    |--------------------------------------------------------------------------
    | Failed mails and queue
    |--------------------------------------------------------------------------
    | While the page "Failed mails and queue" (the feature mail_queue) is used, a mail that could
    | not be sent is kept (encrypted) so that it can be sent again from the page.
    | keep_days: how many days such a mail is kept (default 30).
    */
    'mail_queue' => [
        'keep_days' => env('EXMENT_MAIL_QUEUE_KEEP_DAYS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | File server (ISS00293)
    |--------------------------------------------------------------------------
    | file_server_workspace_create: who may make a workspace. "admin" (system permission; the default) or "all".
    |   A new feature is not open to all users until an administrator says so.
    | file_server_max_file_size: the largest file, in bytes (default 2 GB; 0: no limit but the space of the workspace).
    | file_server_max_uploads: the uploads in parts a user may have not finished at the same time.
    | file_server_max_upload_bytes: the bytes those uploads may say they will send, all together (default 10 GB; 0: no limit).
    | file_server_soffice_prefix: a command put before LibreOffice, to run it without the network
    |   (e.g. "unshare -rn" or "firejail --net=none --quiet"). Office files may link to the outside:
    |   run LibreOffice where it cannot reach the network (ISS00433).
    | file_server_soffice_path: LibreOffice (soffice) to make the PDF preview of Office files. Empty: no preview.
    | file_server_soffice_url: a converter of its own on the inner network instead (Gotenberg with LibreOffice,
    |   e.g. http://office:3000; docker-exment's docker-compose.office.yml). Used before soffice_path (ISS01704).
    |   Put the converter on a network that cannot go out (an Office file may fetch linked pictures or objects):
    |   no port to the outside, no Internet, no cloud metadata, no database; and start Gotenberg with
    |   --libreoffice-deny-private-ips --libreoffice-deny-public-ips --api-disable-download-from --webhook-disable.
    |   With Basic auth on Gotenberg: http://user:password@office:3000 (sent as a header, not in the address).
    |   Not followed to another address (no redirect). file_server_soffice_max_pdf_bytes: the largest PDF taken.
    */
    'file_server_workspace_create' => env('EXMENT_FILE_SERVER_WORKSPACE_CREATE', 'admin'),
    'file_server_max_file_size' => env('EXMENT_FILE_SERVER_MAX_FILE_SIZE', 2147483648),
    'file_server_max_uploads' => env('EXMENT_FILE_SERVER_MAX_UPLOADS', 20),
    'file_server_max_upload_bytes' => env('EXMENT_FILE_SERVER_MAX_UPLOAD_BYTES', 10737418240),
    'file_server_soffice_prefix' => env('EXMENT_FILE_SERVER_SOFFICE_PREFIX'),
    // the shortest password of a share link; whether /share/{token} takes the IP filter of the web too
    // (read when the routes are made: run "php artisan route:cache" again after changing it, when the routes are cached)
    'file_server_share_password_min' => env('EXMENT_FILE_SERVER_SHARE_PASSWORD_MIN', 8),
    'file_server_share_web_ip_filter' => env('EXMENT_FILE_SERVER_SHARE_WEB_IP_FILTER', false),
    'file_server_soffice_path' => env('EXMENT_FILE_SERVER_SOFFICE_PATH'),
    'file_server_soffice_url' => env('EXMENT_FILE_SERVER_SOFFICE_URL'),
    'file_server_soffice_max_pdf_bytes' => env('EXMENT_FILE_SERVER_SOFFICE_MAX_PDF_BYTES', 209715200),
    'file_server_soffice_timeout' => env('EXMENT_FILE_SERVER_SOFFICE_TIMEOUT', 120),
    // the file server in WebDAV answers over https only (the app password is in every request);
    // true lets it answer plain http too, for a test site of its own only
    'file_server_dav_allow_http' => env('EXMENT_FILE_SERVER_DAV_ALLOW_HTTP', false),
    // share links for people outside (phase 3): false stops them.
    // file_server_share_max_days: the latest end of a new link, in days (0: none, an end is not needed).
    // file_server_share_default_days: the end of a new link given none, and the date the dialog starts with
    // (0: no end, when max_days allows it). The links made before keep their end, or none.
    'file_server_external_share' => env('EXMENT_FILE_SERVER_EXTERNAL_SHARE', true),
    'file_server_share_max_days' => env('EXMENT_FILE_SERVER_SHARE_MAX_DAYS', 90),
    'file_server_share_default_days' => env('EXMENT_FILE_SERVER_SHARE_DEFAULT_DAYS', 30),
    'file_server_share_path' => env('EXMENT_FILE_SERVER_SHARE_PATH', 'share'),

    // the first part of the address of the documents sent by mail (ISS02990, S5): /receive/{key}
    'document_receive_path' => env('EXMENT_DOCUMENT_RECEIVE_PATH', 'receive'),
    // the limits of each request link (0: none), and the types it does not take (ISS00410)
    'file_server_request_max_files' => env('EXMENT_FILE_SERVER_REQUEST_MAX_FILES', 100),
    'file_server_request_max_bytes' => env('EXMENT_FILE_SERVER_REQUEST_MAX_BYTES', 1073741824),
    'file_server_request_max_file_size' => env('EXMENT_FILE_SERVER_REQUEST_MAX_FILE_SIZE', 104857600),
    // empty: the list of ShareLinks::DEFAULT_DENIED_EXTENSIONS. allow: only these types (empty: all but the denied)
    'file_server_request_deny_extensions' => env('EXMENT_FILE_SERVER_REQUEST_DENY_EXTENSIONS', ''),
    'file_server_request_allow_extensions' => env('EXMENT_FILE_SERVER_REQUEST_ALLOW_EXTENSIONS', ''),
    // the largest folder downloaded as a zip, in bytes (0: no limit); the largest image a thumbnail is made of, in pixels
    'file_server_zip_max_bytes' => env('EXMENT_FILE_SERVER_ZIP_MAX_BYTES', 2147483648),
    // 0: no limit. About 4 bytes a pixel are used, so the default fits a memory_limit of 128M
    'file_server_preview_max_pixels' => env('EXMENT_FILE_SERVER_PREVIEW_MAX_PIXELS', 20000000),
    // the largest file made into a preview by Imagick or LibreOffice, in bytes (0: no limit)
    'file_server_preview_max_bytes' => env('EXMENT_FILE_SERVER_PREVIEW_MAX_BYTES', 104857600),
    // the search (phase 4): the text of the files. PDF needs pdftotext (poppler-utils; found in /usr/bin when empty);
    // OCR of images and scanned PDF needs tesseract (only when its path is set) and its languages
    'file_server_text_max_chars' => env('EXMENT_FILE_SERVER_TEXT_MAX_CHARS', 1000000),
    'file_server_text_timeout' => env('EXMENT_FILE_SERVER_TEXT_TIMEOUT', 120),
    'file_server_pdftotext_path' => env('EXMENT_FILE_SERVER_PDFTOTEXT_PATH'),
    'file_server_ocr_path' => env('EXMENT_FILE_SERVER_OCR_PATH'),
    'file_server_ocr_lang' => env('EXMENT_FILE_SERVER_OCR_LANG', 'jpn+eng'),
    'file_server_ocr_max_pages' => env('EXMENT_FILE_SERVER_OCR_MAX_PAGES', 10),
    // true: search in Meilisearch (the host of config/meilisearch.php); the database when it cannot be reached.
    // After it is turned on: php artisan exment:file-server-index
    'file_server_meili' => env('EXMENT_FILE_SERVER_MEILI', false),
    'file_server_meili_index' => env('EXMENT_FILE_SERVER_MEILI_INDEX', 'exment_files'),

    /*
    |--------------------------------------------------------------------------
    | File server, phase 5 (ISS00379)
    |--------------------------------------------------------------------------
    | audit: write who did what. audit_days: remove the older lines (0: keep all).
    | notify: tell the followers (the bell); notify_mail: and send mails.
    */
    'file_server_audit' => env('EXMENT_FILE_SERVER_AUDIT', true),
    'file_server_audit_days' => env('EXMENT_FILE_SERVER_AUDIT_DAYS', 0),
    'file_server_notify' => env('EXMENT_FILE_SERVER_NOTIFY', true),
    'file_server_notify_mail' => env('EXMENT_FILE_SERVER_NOTIFY_MAIL', true),

    /*
    |--------------------------------------------------------------------------
    | The web installer
    |--------------------------------------------------------------------------
    | The install runs in steps (install/step): each request works for about
    | install_step_seconds (it ends the migration it is in), well under the
    | timeout of a proxy (nginx: 60 seconds). install_poll_ms: how often the
    | page asks for the progress while a step is working.
    */
    'install_step_seconds' => env('EXMENT_INSTALL_STEP_SECONDS', 15),
    'install_poll_ms' => env('EXMENT_INSTALL_POLL_MS', 1500),

    /*
    |--------------------------------------------------------------------------
    | Document layouts (forms without templates)
    |--------------------------------------------------------------------------
    | font_file: the path of a TrueType font (.ttf) every layout embeds (a
    | subset: only the letters used), as Noto Sans JP or IPAex Gothic; all the
    | presets and the documents of the sales pack use it. Only a layout whose
    | definition says "font": "cid0jp" does not. It is read only; it is made
    | into the font of TCPDF once, in storage/app/document_fonts (writable by
    | the web server; a font replaced, or two of the same file name, are fonts of
    | their own there). Without it (or if it cannot be read), the PDF uses the CID font
    | cid0jp (no font in the PDF: smaller, the letters as the viewer has them).
    | font_files: a font of a language instead of font_file (the letters of the language may not be in
    | it: Vietnamese needs a font with its accented letters, as Noto Sans), by
    | EXMENT_DOCUMENT_FONT_FILE_<LANGUAGE> (EXMENT_DOCUMENT_FONT_FILE_VI, ..._ZH_CN); the language is
    | the document's (its layout's, else APP_LOCALE), not the viewer's. A letter the font has not is logged (DocumentRenderer).
    | number_formats: the formats of the numbers of each kind of document, as
    | ['invoice' => 'INV-{YYYY}{MM}-{SEQ:4}'] (Services\Document\DocumentNumbers;
    | the kinds not here keep DocumentNumbers::DEFAULT_FORMATS).
    */
    'document_layout' => [
        'font_file' => env('EXMENT_DOCUMENT_FONT_FILE'),
        'font_files' => [
            'ja' => env('EXMENT_DOCUMENT_FONT_FILE_JA'),
            'en' => env('EXMENT_DOCUMENT_FONT_FILE_EN'),
            'vi' => env('EXMENT_DOCUMENT_FONT_FILE_VI'),
            'de' => env('EXMENT_DOCUMENT_FONT_FILE_DE'),
            'es' => env('EXMENT_DOCUMENT_FONT_FILE_ES'),
            'ko' => env('EXMENT_DOCUMENT_FONT_FILE_KO'),
            'zh_CN' => env('EXMENT_DOCUMENT_FONT_FILE_ZH_CN'),
        ],
        'number_formats' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | The "Update" button of the dashboard
    |--------------------------------------------------------------------------
    |
    | When the files are newer than the database, the dashboard tells the system administrators,
    | with a button that runs the update (SystemController::runUpdate()). Off on a site whose
    | updates are run by someone else (a hosting service runs them for every site): then the
    | dashboard says nothing of it and the button's address answers 404.
    |
    */
    'pending_update_button' => env('EXMENT_PENDING_UPDATE_BUTTON', true),
];
