<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\PluginType;
use Exceedone\Exment\Enums\RoleType;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\RoleGroupPermission;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Ai\AiTableAccess;
use Exceedone\Exment\Services\DemoMode;
use Exceedone\Exment\Services\FeaturePacks;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\PluginDistribution\AdminNotices;
use Exceedone\Exment\Services\PluginDistribution\BundledPlugins;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Admin setting → Feature management: the features of Exment and of the
 * plugins on one page. For each: whether it is used, who may use it, and
 * whether its menu is shown. The system administrators only (Auth\Permission,
 * "feature"). See Services\Features for the rules.
 *
 * The plugins keep what they had: whether one is active is shown here and
 * changed on the page of the plugin (it checks what a plugin needs to be
 * active); who may use it is the plugin_access permission of the role groups
 * (the same rows as the page of the role groups); only its menu flag is kept
 * in the setting.
 */
class FeatureController extends AdminControllerBase
{
    /** The items shown of what a pack would add. */
    public const PENDING_MAX = 10;

    public function __construct()
    {
        $this->setPageInfo(exmtrans('feature.header'), exmtrans('feature.header'), exmtrans('feature.description'), 'fa-toggle-on');
    }

    /**
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        // the new features are on this page: the notice of the dashboard has told its news
        try {
            AdminNotices::markKnown(AdminNotices::newFeatureKeys());
        } catch (\Throwable $e) {
            \Log::warning('[Exment] the new features known: ' . $e->getMessage());
        }

        $roleGroups = RoleGroup::query()->orderBy('role_group_order')->orderBy('id')->get(['id', 'role_group_view_name'])
            ->map(function ($group) {
                return ['id' => intval($group->id), 'name' => strval($group->role_group_view_name)];
            })->all();

        // the features by their category (the tabs); those of a plugin under their plugin
        $categories = array_fill_keys(array_diff(Features::CATEGORIES, [Features::CATEGORY_PLUGIN]), []);
        $byPlugin = [];
        $notFound = [];
        foreach (Features::definitions() as $key => $definition) {
            // a feature no screen uses yet
            if (!empty($definition['hidden'])) {
                continue;
            }
            $row = $this->featureRow(strval($key), $definition);
            if (isset($definition['plugin'])) {
                $plugin = Features::pluginOf(strval($key));
                if (isset($plugin)) {
                    $byPlugin[$plugin->plugin_name][] = $row;
                } else {
                    // its plugin is not found by the name it gives: listed under that name (it was
                    // not drawn at all before, and could not be turned on)
                    $notFound[is_scalar($definition['plugin']) ? strval($definition['plugin']) : ''][] = $row;
                }
                continue;
            }
            $category = strval($definition['category'] ?? Features::CATEGORY_CORE);
            // the features of the AI: only on a site with the AI (without them, no tab of the AI)
            if ($category === Features::CATEGORY_AI && !Features::aiEnabled()) {
                continue;
            }
            $categories[$category][] = $row;
        }

        $plugins = [];
        foreach (Plugin::query()->orderBy('plugin_view_name')->get() as $plugin) {
            $plugins[] = $this->pluginRow($plugin) + ['features' => $byPlugin[$plugin->plugin_name] ?? []];
        }
        $pluginsNotFound = [];
        foreach ($notFound as $name => $rows) {
            $pluginsNotFound[] = ['name' => strval($name), 'features' => $rows];
        }

        $this->AdminContent($content);
        $content->row(view('exment::feature.index', [
            'categories' => $categories,
            'plugins' => $plugins,
            'plugins_not_found' => $pluginsNotFound,
            'role_groups' => $roleGroups,
            'action' => admin_url('feature'),
            'role_group_url' => admin_url('role_group'),
            'system_url' => admin_url('system'),
            'menu_url' => admin_url('auth/menu'),
            'read_only' => DemoMode::enabled(),
            // the free official plugins bundled with Exment (ISS00419)
            'bundled' => $this->bundledRows(),
            'bundled_url' => admin_url('feature/bundled'),
            'bundled_updates' => BundledPlugins::updatesAllowed(),
            // the tables AI can see: one setting for every AI (its page: ai_tables)
            'ai_tables' => AiDataFilter::settingShown() && \Exment::user()->isAdministrator() ? AiTableAccess::summary() : null,
        ]));
        return $content;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function bundledRows(): array
    {
        try {
            return array_map(function ($row) {
                return $row + ['edit_url' => isset($row['plugin_id']) ? admin_urls('plugin', $row['plugin_id'], 'edit') : null];
            }, BundledPlugins::rows());
        } catch (\Throwable $e) {
            \Log::warning('[Exment] the bundled plugins: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * A bundled plugin: install it, update it to the bundled version, or go
     * back to the version before (the administrator chose it).
     *
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function bundled(Request $request, string $uuid, string $action)
    {
        if (DemoMode::enabled()) {
            admin_toastr(DemoMode::message(), 'error');
            return redirect(admin_url('feature'));
        }
        // a site run by its provider keeps the versions to itself (only the first install)
        if (!BundledPlugins::updatesAllowed() && ($action === 'rollback' || BundledPlugins::installed($uuid) !== null)) {
            admin_toastr(exmtrans('plugin_distribution.error_updates_off'), 'error');
            return redirect(admin_url('feature'));
        }
        try {
            $plugin = $action === 'rollback' ? BundledPlugins::rollback($uuid) : BundledPlugins::install($uuid);
            // as HTML: the name and the version escaped
            admin_toastr(admin_html_message(exmtrans($action === 'rollback' ? 'plugin_distribution.rolled_back' : 'plugin_distribution.installed', [
                'name' => esc_html($plugin->plugin_view_name),
                'version' => esc_html($plugin->version),
            ])));
        } catch (\Throwable $e) {
            \Log::warning('[Exment] the bundled plugin ' . $uuid . ': ' . $e->getMessage());
            admin_toastr(admin_html_message(esc_html($e->getMessage())), 'error');
        }
        return redirect(admin_url('feature'));
    }

    /**
     * A release of an official plugin downloaded by hand (its zip and its
     * signed record): checked, then installed or updated (the version before is kept).
     *
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function bundledUpload(Request $request)
    {
        if (DemoMode::enabled()) {
            admin_toastr(DemoMode::message(), 'error');
            return redirect(admin_url('feature'));
        }
        if (!BundledPlugins::updatesAllowed()) {
            admin_toastr(exmtrans('plugin_distribution.error_updates_off'), 'error');
            return redirect(admin_url('feature'));
        }
        $zip = $request->file('bundled_zip');
        $json = $request->file('bundled_json');
        if (!$zip instanceof UploadedFile || !$json instanceof UploadedFile || !$zip->isValid() || !$json->isValid()) {
            admin_toastr(exmtrans('plugin_distribution.error_upload_files'), 'error');
            return redirect(admin_url('feature'));
        }
        try {
            $plugin = BundledPlugins::installUploaded(strval($zip->getRealPath()), strval($json->getRealPath()));
            admin_toastr(admin_html_message(exmtrans('plugin_distribution.installed', [
                'name' => esc_html($plugin->plugin_view_name),
                'version' => esc_html($plugin->version),
            ])));
        } catch (\Throwable $e) {
            \Log::warning('[Exment] an uploaded official plugin: ' . $e->getMessage());
            admin_toastr(admin_html_message(esc_html($e->getMessage())), 'error');
        }
        return redirect(admin_url('feature'));
    }

    /**
     * [Update] of a pack: turned on, and what the site lacks of the version of now is made (also
     * what an undo declined). What the site has is left as it is.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function packUpdate(Request $request, string $key)
    {
        if (!FeaturePacks::exists($key) || Features::locked($key)) {
            abort(404);
        }
        try {
            FeaturePacks::turnOn($key);
            FeaturePacks::install($key);
            admin_toastr(exmtrans('feature.pack_updated', ['name' => Features::label($key)]));
            // tables of the pack created as JSON because they cannot have typed columns (M3)
            \Exceedone\Exment\Services\Storage\NewTableStorage::flashNotes();
        } catch (\Throwable $e) {
            \Log::error('[Exment] the update of the pack of ' . $key . ': ' . $e->getMessage());
            admin_toastr(exmtrans('feature.pack_update_failed', ['name' => Features::label($key)]), 'error');
        }
        return redirect(admin_url('feature'));
    }

    /**
     * [Undo the last update] of a pack: what it made and that holds no data is removed; what holds
     * data is kept and said.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function packUndo(Request $request, string $key)
    {
        if (!FeaturePacks::exists($key) || Features::locked($key) || FeaturePacks::lastUpdate($key) === null) {
            abort(404);
        }
        $result = FeaturePacks::undoLastUpdate($key);
        $message = strval(exmtrans('feature.pack_undone', ['name' => Features::label($key), 'count' => count($result['removed'])]));
        if (count($result['kept']) > 0) {
            $message .= ' ' . strval(exmtrans('feature.pack_undo_kept', ['items' => implode(strval(exmtrans('common.separate_word')), $result['kept'])]));
        }
        admin_toastr($message, count($result['kept']) > 0 ? 'warning' : 'success');
        return redirect(admin_url('feature'));
    }

    /**
     * [Undo what MCP made last] (ISS02962): the table, the columns or the menu item of the last
     * tool that made something; what holds data is kept and said. Not a tool of MCP: a person
     * does it here.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function mcpUndo(Request $request)
    {
        $owner = \Exceedone\Exment\Services\Mcp\TableBuilder::OWNER;
        if (\Exceedone\Exment\Services\SchemaUpdates::last($owner) === null) {
            abort(404);
        }
        $result = \Exceedone\Exment\Services\SchemaUpdates::undoLast($owner);
        $user = \Exment::user();
        if ($user instanceof \Exceedone\Exment\Model\LoginUser) {
            \Exceedone\Exment\Services\Mcp\TableBuilder::log('mcp/undo', ['removed' => $result['removed'], 'kept' => $result['kept']], $user);
        }
        $message = strval(exmtrans('feature.mcp_undone', ['count' => count($result['removed'])]));
        if (count($result['kept']) > 0) {
            $message .= ' ' . strval(exmtrans('feature.pack_undo_kept', ['items' => implode(strval(exmtrans('common.separate_word')), $result['kept'])]));
        }
        admin_toastr($message, count($result['kept']) > 0 ? 'warning' : 'success');
        return redirect(admin_url('feature'));
    }

    /** Whether the site has the pack and lacks something of the version of now. */
    protected function packPending(string $key): bool
    {
        try {
            $changes = FeaturePacks::pendingChanges($key);
            return count($changes['tables']) + count($changes['columns']) > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The × of the notice of new features (the dashboard): not told of again.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function noticesKnown(Request $request)
    {
        AdminNotices::markKnown(AdminNotices::newFeatureKeys());
        \Exceedone\Exment\Services\FeaturePacks::clearNotices();
        \Exceedone\Exment\Services\Storage\StorageDefaults::noticeKnown();
        return response()->json(['result' => true]);
    }

    /**
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function store(Request $request)
    {
        if (DemoMode::enabled()) {
            admin_toastr(DemoMode::message(), 'error');
            return redirect(admin_url('feature'));
        }

        // the last field of the form: without it, the form was cut (max_input_vars) and is not saved
        if (strval($request->input('complete')) !== '1') {
            admin_toastr(exmtrans('feature.message_incomplete'), 'error');
            return redirect(admin_url('feature'));
        }
        $input = (array)$request->input('features', []);
        $values = [];
        $definitions = Features::definitions();
        foreach ($definitions as $key => $definition) {
            if (Features::locked(strval($key)) || !array_key_exists($key, $input)) {
                continue;
            }
            $row = (array)$input[$key];
            $values[$key] = [
                'enabled' => boolval(array_get($row, 'enabled', false)),
                // "all": null; chosen groups: the list (none: the system administrators only)
                'role_groups' => strval(array_get($row, 'all', '1')) === '1' || !$definition['who'] ? null : (array)array_get($row, 'role_groups', []),
                'menu' => boolval(array_get($row, 'menu', false)),
            ];
        }

        // a feature of AI turned on without an agreement to the AI data policy: not saved (ISS00136)
        $aiConsents = [];
        foreach ($values as $key => $value) {
            if (!Features::isAi(strval($key)) || !boolval($value['enabled']) || boolval(Features::setting(strval($key))['enabled']) || !is_null(Features::aiConsent(strval($key)))) {
                continue;
            }
            if (strval(array_get((array)$input[$key], 'ai_consent')) !== '1') {
                admin_toastr(exmtrans('feature.ai_consent_needed', ['name' => Features::label(strval($key))]), 'error');
                return redirect(admin_url('feature'));
            }
            $aiConsents[] = strval($key);
        }

        // how many features change (for the message after the save)
        $groups = fn ($g) => is_array($g) ? collect($g)->map(fn ($v) => intval($v))->unique()->sort()->values()->all() : null;
        $changed = 0;
        foreach ($values as $key => $value) {
            $now = Features::setting(strval($key));
            if (boolval($now['enabled']) !== boolval($value['enabled']) || boolval($now['menu']) !== boolval($value['menu']) || $groups($now['role_groups']) !== $groups($value['role_groups'])) {
                $changed++;
            }
        }

        // the features with a pack that are turned on now, or that are on with their pack not all
        // there (an install that stopped on the way): they install it, below
        // [key => true when it is turned on now]
        $packsOn = [];
        foreach (FeaturePacks::keys() as $key) {
            if (!boolval($values[$key]['enabled'] ?? false)) {
                continue;
            }
            $turnedOn = !Features::setting($key)['enabled'];
            if ($turnedOn || FeaturePacks::incomplete($key)) {
                $packsOn[$key] = $turnedOn;
            }
        }

        $pluginInput = (array)$request->input('plugins', []);
        DB::transaction(function () use (&$values, $pluginInput, $definitions, $aiConsents) {
            foreach (Plugin::query()->get() as $plugin) {
                if (!array_key_exists($plugin->plugin_name, $pluginInput)) {
                    continue;
                }
                $row = (array)$pluginInput[$plugin->plugin_name];
                $values[Features::PLUGIN_PREFIX . $plugin->plugin_name] = ['menu' => boolval(array_get($row, 'menu', false))];
                if ($this->pluginAccessFiltered($plugin) && !boolval($plugin->getOption('all_user_enabled'))) {
                    // only what was changed on this page (what was changed meanwhile on the page of the role groups stays)
                    $shown = array_map('intval', (array)json_decode(strval(array_get($row, 'shown', '[]')), true));
                    $this->savePluginAccess($plugin, $shown, array_map('intval', (array)array_get($row, 'role_groups', [])));
                }
            }
            Features::save($values);
            foreach ($aiConsents as $key) {
                Features::keepAiConsent($key, \Exment::getUserId());
            }
            // the cache of the settings, once they are in the database
            \Exceedone\Exment\Model\System::clearCacheAfterCommit();

            // a feature turned on with its menu: its menu again when the row was removed
            foreach ($values as $key => $value) {
                if (array_key_exists($key, $definitions) && boolval($value['enabled'] ?? false) && $value['menu']) {
                    foreach (Features::menusOf($definitions[$key]) as $menuName) {
                        $this->ensureSystemMenu($menuName);
                    }
                }
            }
        });

        // the packs, after the settings are saved: they make tables (outside of a transaction)
        foreach ($packsOn as $key => $turnedOn) {
            try {
                FeaturePacks::install($key);
                // the link: HTML, with the text escaped (exment-admin-core shows the other messages as text)
                admin_success(Features::label($key), admin_html_message(e(exmtrans('feature.pack_installed', ['name' => Features::label($key)]))
                    . ' <a href="' . e(admin_url('role_group')) . '">' . e(exmtrans('feature.role_group_link')) . '</a>'));
            } catch (\Throwable $e) {
                \Log::error($e);
                // turned on now: off again, the next "use" installs it again. Already on (its pack
                // was not all there): it stays on for its users, the next save tries again
                if ($turnedOn) {
                    FeaturePacks::turnOff($key);
                }
                admin_toastr(exmtrans('feature.pack_failed', ['name' => esc_html(Features::label($key))]), 'error');
                return redirect(admin_url('feature'));
            }
        }

        // tables of the packs created as JSON because they cannot have typed columns (M3)
        \Exceedone\Exment\Services\Storage\NewTableStorage::flashNotes();
        admin_toastr($changed > 0 ? exmtrans('feature.message_saved_count', ['count' => $changed]) : exmtrans('feature.message_saved'));
        return redirect(admin_url('feature'));
    }

    /**
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    protected function featureRow(string $key, array $definition): array
    {
        $requires = $definition['requires'];
        // the button goes to a page of the feature it needs (AI-OCR and the chatbot: the guard of the
        // AI agents), which answers "not found" while that one is off: a note to turn it on instead
        $action = Features::action($key);
        $actionRequires = isset($action, $requires) && Features::exists($requires) && !Features::enabled($requires);
        // a feature of AI: the same features the save asks the agreement for
        $isAi = Features::isAi($key);
        return [
            'key' => $key,
            'label' => Features::label($key),
            'description' => Features::description($key),
            'setting' => Features::setting($key),
            'new' => Features::isNew($key),
            'locked' => Features::locked($key),
            'reason' => Features::reason($key),
            'who' => $definition['who'],
            // who is not asked: for a plugin, those who may use the plugin; for Exment's own
            // (as Tuning), the system administrators (its page is an admin setting)
            'who_text' => $definition['who'] ? null : exmtrans(isset($definition['plugin']) ? 'feature.who_plugin' : (isset($definition['pack']) ? 'feature.who_pack' : 'feature.who_system_admin')),
            'requires' => isset($requires) && Features::exists($requires) ? Features::label($requires) : null,
            'has_menu' => count(Features::menusOf($definition)) > 0,
            'menu_exists' => count(Features::menusOf($definition)) > 0 && collect(Features::menusOf($definition))->every(fn ($menu) => in_array($menu, $this->systemMenuNames(), true)),
            'note' => $key === Features::STUDIO ? exmtrans('feature.studio_note') : (isset($definition['pack']) ? $this->packNote($key) : null),
            // a feature of Exment without a page of its own in the manual: the page of Feature management
            'manual_url' => Features::manualUrl($key) ?? (isset($definition['plugin']) ? null : getManualUrl('feature')),
            // the heading it is under in its tab (Features::GROUPS; null: under its plugin)
            'group' => Features::group($key),
            // a feature that installs tables, menus... (FeaturePacks)
            'pack' => isset($definition['pack']),
            // a pack the site has that lacks something (an update), and its last update (an undo)
            'pack_update' => isset($definition['pack']) && !Features::locked($key) && $this->packPending($key),
            'pack_undo' => isset($definition['pack']) && !Features::locked($key) && FeaturePacks::lastUpdate($key) !== null,
            // what MCP made last (ISS02962): taken back where no data is, by a person, here
            'mcp_undo' => $key === Features::MCP_BUILD && \Exceedone\Exment\Services\SchemaUpdates::last(\Exceedone\Exment\Services\Mcp\TableBuilder::OWNER) !== null,
            'action' => $actionRequires ? null : $action,
            'action_requires' => $actionRequires ? Features::label($requires) : null,
            // a feature of AI: the policy and the consent the first time (ISS00136)
            'ai' => $isAi,
            'ai_consent' => $isAi ? Features::aiConsent($key) : null,
            'ai_policy_url' => $isAi ? Features::aiPolicyUrl() : null,
        ];
    }

    /**
     * The note of a feature that installs a pack, and what to do when it is on with its pack not
     * all there (saving installs what is missing).
     */
    protected function packNote(string $key): string
    {
        $note = strval(exmtrans('feature.pack_note'));
        try {
            if (Features::setting($key)['enabled'] && FeaturePacks::incomplete($key)) {
                $note .= ' ' . strval(exmtrans('feature.pack_incomplete'));
            } elseif (FeaturePacks::outdated($key)) {
                $note .= ' ' . strval(exmtrans('feature.pack_outdated')) . static::pendingText(FeaturePacks::pendingChanges($key));
            } elseif (Features::setting($key)['enabled'] && $this->packPending($key)) {
                $note .= ' ' . strval(exmtrans('feature.pack_pending')) . static::pendingText(FeaturePacks::pendingChanges($key));
            }
            // the last update, which can be undone
            $last = FeaturePacks::lastUpdate($key);
            if (isset($last)) {
                $note .= ' ' . strval(exmtrans('feature.pack_last_update', ['at' => strval($last['at'] ?? ''), 'count' => count((array) ($last['tables'] ?? [])) + count((array) ($last['columns'] ?? []))]));
            }
            // the version of the pack, and the one the site installed when it differs
            $version = FeaturePacks::version($key);
            if (isset($version)) {
                $installed = FeaturePacks::installedVersion($key);
                $note .= ' ' . (isset($installed) && $installed !== $version
                    ? strval(exmtrans('feature.pack_version_installed', ['version' => $version, 'installed' => $installed]))
                    : strval(exmtrans('feature.pack_version', ['version' => $version])));
            }
        } catch (\Throwable $e) {
            \Log::warning('[Exment] the pack of ' . $key . ': ' . $e->getMessage());
        }
        return $note;
    }

    /**
     * What turning a pack on would add, in words: the tables, then the columns of each table
     * (at most PENDING_MAX items, then how many more).
     *
     * @param array{tables: string[], columns: array<string, string[]>} $changes
     */
    protected static function pendingText(array $changes): string
    {
        $items = [];
        foreach ($changes['tables'] as $table) {
            $items[] = strval(exmtrans('feature.pack_changes_table', ['table' => $table]));
        }
        foreach ($changes['columns'] as $table => $columns) {
            $items[] = strval(exmtrans('feature.pack_changes_columns', ['table' => $table, 'columns' => implode(strval(exmtrans('common.separate_word')), $columns)]));
        }
        if (count($items) === 0) {
            return '';
        }
        $more = count($items) - static::PENDING_MAX;
        $items = array_slice($items, 0, static::PENDING_MAX);
        return ' ' . strval(exmtrans('feature.pack_changes', ['items' => implode(strval(exmtrans('common.separate_word')), $items)]))
            . ($more > 0 ? strval(exmtrans('feature.pack_changes_more', ['count' => $more])) : '');
    }

    /**
     * @return array<string, mixed>
     */
    protected function pluginRow(Plugin $plugin): array
    {
        $filtered = $this->pluginAccessFiltered($plugin);
        $allUsers = boolval($plugin->getOption('all_user_enabled'));
        return [
            'name' => $plugin->plugin_name,
            'label' => $plugin->plugin_view_name,
            'version' => $plugin->version,
            'enabled' => boolval($plugin->active_flg),
            'edit_url' => admin_urls('plugin', $plugin->id, 'edit'),
            // who may use it: "all" when it does not ask (its type, or its option)
            'everyone' => !$filtered || $allUsers,
            'everyone_reason' => !$filtered ? exmtrans('feature.plugin_everyone_type') : ($allUsers ? exmtrans('feature.plugin_everyone_option') : null),
            'role_groups' => $filtered ? $this->pluginAccessGroups($plugin) : [],
            'menu' => !Features::hidesPluginMenu($plugin->plugin_name),
        ];
    }

    protected function pluginAccessFiltered(Plugin $plugin): bool
    {
        foreach ((array)$plugin->plugin_types as $type) {
            if (in_array($type, PluginType::PLUGIN_TYPE_FILTER_ACCESSIBLE())) {
                return true;
            }
        }
        return false;
    }

    /**
     * The role groups given "plugin_access" for the plugin.
     *
     * @return int[]
     */
    protected function pluginAccessGroups(Plugin $plugin): array
    {
        // the permissions of every plugin, read once for the page (one query for each before)
        if (!isset($this->pluginPermissions)) {
            $this->pluginPermissions = RoleGroupPermission::query()->where('role_group_permission_type', RoleType::PLUGIN)->get()->groupBy('role_group_target_id')->toBase();
        }
        return $this->pluginPermissions->get($plugin->id, collect())
            ->filter(function (RoleGroupPermission $permission) {
                return in_array(Permission::PLUGIN_ACCESS, (array)$permission->permissions, true);
            })->pluck('role_group_id')->map(function ($id) {
                return intval($id);
            })->values()->all();
    }

    /**
     * Give "plugin_access" to the role groups checked on the page that were
     * not checked when it was shown, and take it from those unchecked. The
     * other groups, and the other permissions of the plugin (as
     * plugin_setting), stay.
     *
     * @param int[] $shown the groups checked when the page was shown
     * @param int[] $checked the groups checked now
     */
    protected function savePluginAccess(Plugin $plugin, array $shown, array $checked): void
    {
        $add = array_diff($checked, $shown);
        $remove = array_diff($shown, $checked);
        foreach (array_merge($add, $remove) as $groupId) {
            if (!RoleGroup::query()->whereKey($groupId)->exists()) {
                continue;
            }
            $permission = RoleGroupPermission::firstOrNew([
                'role_group_id' => $groupId,
                'role_group_permission_type' => RoleType::PLUGIN,
                'role_group_target_id' => $plugin->id,
            ]);
            $list = array_values(array_filter((array)($permission->permissions ?? [])));
            $want = in_array($groupId, $add, true);
            if (in_array(Permission::PLUGIN_ACCESS, $list, true) === $want) {
                continue;
            }
            $permission->permissions = $want ? array_merge($list, [Permission::PLUGIN_ACCESS]) : array_values(array_diff($list, [Permission::PLUGIN_ACCESS]));
            // the history of the changes (ISS02840)
            \Exceedone\Exment\Services\LogManagement\PermissionChanges::around($groupId, function () use ($permission) {
                $permission->save();
            });
        }
    }

    /** @var \Illuminate\Support\Collection<array-key, \Illuminate\Database\Eloquent\Collection<int, RoleGroupPermission>>|null */
    protected $pluginPermissions;

    /** @var array<int, string>|null */
    protected $systemMenus;

    /**
     * The names of the system menus, read once for the page.
     *
     * @return array<int, string>
     */
    protected function systemMenuNames(): array
    {
        if (!isset($this->systemMenus)) {
            $this->systemMenus = DB::table(config('admin.database.menu_table', 'admin_menu'))->where('menu_type', 'system')->pluck('menu_name')->map(fn ($n) => strval($n))->all();
        }
        return $this->systemMenus;
    }

    protected function systemMenuExists(string $menuName): bool
    {
        return DB::table(config('admin.database.menu_table', 'admin_menu'))->where('menu_type', 'system')->where('menu_name', $menuName)->exists();
    }

    /**
     * Make the system menu of a feature when the site has none (it was
     * removed to hide the feature): in its group of a new site's menu when the
     * site has it (the file server in "Groupware", Studio in "Settings: Data &
     * Screens", on a site with the menu of 8.0.0 the group of the admin screens
     * it has there), else after the home for the file server and at the end of
     * "Admin Setting" for the others.
     */
    protected function ensureSystemMenu(string $menuName): void
    {
        $table = config('admin.database.menu_table', 'admin_menu');
        if ($this->systemMenuExists($menuName)) {
            return;
        }
        $define = array_get(\Exceedone\Exment\Services\CoreExtensions::systemMenus(), $menuName);
        if (!is_array($define)) {
            return;
        }
        $parentId = 0;
        $order = 1;
        $home = DB::table($table)->where('menu_type', 'system')->where('menu_name', 'home')->first();
        // the group of a new site's menu (system_template) when the site has it, else "Admin Setting"
        $group = \Exceedone\Exment\Services\MenuArranger::groupOf($menuName) ?? array_get(['file_server' => 'groupware', 'studio' => 'admin_data'], $menuName);
        $parent = isset($group) ? DB::table($table)->where('menu_name', $group)->where('menu_type', 'parent_node')->first() : null;
        if (!isset($parent) && $menuName !== 'file_server') {
            $parent = DB::table($table)->where('menu_name', 'admin')->where('menu_type', 'parent_node')->first();
        }
        if (isset($parent)) {
            $parentId = intval($parent->id);
            $order = intval(DB::table($table)->where('parent_id', $parentId)->max('order')) + 1;
        } elseif (isset($home)) {
            $parentId = intval($home->parent_id);
            $order = intval($home->order) + 1;
        }
        DB::table($table)->insert([
            'parent_id' => $parentId,
            'order' => $order,
            'title' => \Exceedone\Exment\Model\Menu::systemTitle($menuName),
            'icon' => array_get($define, 'icon'),
            'uri' => array_get($define, 'uri'),
            'menu_type' => 'system',
            'menu_name' => $menuName,
            'menu_target' => $menuName,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
