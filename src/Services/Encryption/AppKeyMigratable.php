<?php

namespace Exceedone\Exment\Services\Encryption;

/**
 * A plugin that keeps secrets encrypted with APP_KEY in tables of its own (ISS00152): the core
 * cannot see them, so the plugin tells them, for exment:app-key status / migrate and before the
 * keys APP_KEY had before are forgotten.
 *
 * The plugin has a class App\Plugins\<PluginName>\AppKeySecrets implementing this (or with the
 * same static method only: a plugin that also runs on an Exment before 7.3.1, which has no such
 * interface). It walks its
 * own values and gives each to $convert, which says what it is ("current", "move", "unreadable")
 * and, for "move", the value to keep instead (the same form: "app:" stays read by
 * Secrets::decrypt, the payload of encrypt() stays read by decrypt()). When not $dryRun, the
 * plugin saves the values to move, each only when it is still the one read (a lock of its row).
 *
 * A plugin that keeps no such secret says so in its config.json: "app_key_secrets": "none".
 * A plugin that does neither is "not checked": the keys before cannot be forgotten while it is
 * there (exment:app-key forget-previous refuses).
 *
 * The options of the plugins (plugins.options) are looked at by the core itself.
 */
interface AppKeyMigratable
{
    /**
     * @param \Closure(string): array{state: string, new: ?string} $convert
     * @return array{current: int, move: int, unreadable: int} the values met (moved when not $dryRun)
     */
    public static function appKeySecrets(\Closure $convert, bool $dryRun): array;
}
