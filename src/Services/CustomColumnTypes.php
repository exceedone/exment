<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\ColumnItems\CustomItem;
use Exceedone\Exment\Enums\ColumnType;

/**
 * Column types added from outside the core (ISS02874, GitHub #606): a plugin or an extension of
 * the site registers a type with its own CustomItem class, and the type is then offered on the
 * column form, saved, shown, searched and filtered as the types of Exment are.
 *
 *   CustomColumnTypes::register('postal_code', [
 *       'class' => PostalCodeItem::class,   // a subclass of CustomItem (e.g. of CustomColumns\Text)
 *       'label' => 'Postal code',           // or ['ja' => '郵便番号', 'en' => 'Postal code']
 *       'icon' => 'fa-envelope',            // a Font Awesome class
 *   ]);
 *
 * The rules:
 * - the key: lower case letters, digits and "_", 3 to 40 characters, starting with a letter; not a
 *   key of the core (ColumnType) and not one registered already (the first one stays).
 * - the class: a subclass of CustomItem. It is given to CustomItem::extend(), as the core does.
 * - the label is text (escaped wherever it is shown), the icon must look like "fa-…" (else none).
 * - what the type shows is escaped as the core text types are: a registered type is never one of
 *   the types whose HTML is shown as it is (ColumnType::COLUMN_TYPE_SHOW_NOT_ESCAPE).
 * - a column whose type is no longer registered (the plugin removed) keeps its data; the form
 *   says the type is unknown (CustomItem::getItem), as for any type that does not exist.
 */
class CustomColumnTypes
{
    /**
     * @var array<string, array{class: class-string<CustomItem>, label: string|array<string, string>, icon: ?string}>
     */
    protected static array $types = [];

    /** whether the types of the plugins were read in this request */
    protected static bool $booted = false;

    /**
     * Read the column types of the active plugins of the type "column" (ISS02874, PR 2), once a
     * request, when the types are first needed. A plugin that cannot be read is logged once and
     * left out; the others are registered. Nothing happens before the database is there.
     */
    public static function boot(): void
    {
        if (static::$booted) {
            return;
        }
        static::$booted = true;
        try {
            $plugins = \Exceedone\Exment\Model\Plugin::getByPluginTypes([\Exceedone\Exment\Enums\PluginType::COLUMN], true);
        } catch (\Throwable $e) {
            // no database yet (install, a command before the setup): the core types only
            return;
        }
        foreach ($plugins as $instance) {
            if (!($instance instanceof Plugin\PluginColumnBase)) {
                continue;
            }
            try {
                foreach ($instance->columnTypes() as $key => $definition) {
                    if (!static::register(strval($key), (array)$definition)) {
                        \Log::warning('column type of a plugin not registered (the key or the class is refused)', ['key' => strval($key)]);
                    }
                }
            } catch (\Throwable $e) {
                \Log::warning('column types of a plugin could not be read', ['exception' => $e]);
            }
        }
    }

    /**
     * Register a type; false (and nothing changes) when the key or the class is refused.
     *
     * @param array<string, mixed> $definition class, label, icon
     */
    public static function register(string $key, array $definition): bool
    {
        $key = trim($key);
        $class = array_get($definition, 'class');
        if (!static::validKey($key) || in_array($key, ColumnType::arrays(), true) || isset(static::$types[$key])) {
            return false;
        }
        if (!is_string($class) || !class_exists($class) || !is_subclass_of($class, CustomItem::class)) {
            return false;
        }
        $label = array_get($definition, 'label', $key);
        $label = is_array($label) ? array_map('strval', array_filter($label, 'is_scalar')) : strval($label);
        $icon = array_get($definition, 'icon');
        $icon = is_string($icon) && preg_match('/\Afa-[a-z0-9-]{1,40}\z/', $icon) === 1 ? $icon : null;
        static::$types[$key] = ['class' => $class, 'label' => $label, 'icon' => $icon];
        CustomItem::extend($key, $class);
        return true;
    }

    public static function validKey(string $key): bool
    {
        return preg_match('/\A[a-z][a-z0-9_]{2,39}\z/', $key) === 1;
    }

    /**
     * Whether a type is one registered here (not of the core).
     *
     * @param mixed $key
     */
    public static function has($key): bool
    {
        static::boot();
        return is_string($key) && isset(static::$types[$key]);
    }

    /**
     * The keys registered.
     *
     * @return string[]
     */
    public static function keys(): array
    {
        static::boot();
        return array_keys(static::$types);
    }

    /**
     * The label of a registered type in the language of the user (English, then the first one,
     * then the key), as plain text.
     */
    public static function label(string $key): string
    {
        $label = static::$types[$key]['label'] ?? $key;
        if (is_array($label)) {
            $locale = strval(app()->getLocale());
            return strval($label[$locale] ?? $label['en'] ?? (reset($label) ?: $key));
        }
        return $label === '' ? $key : $label;
    }

    public static function icon(string $key): ?string
    {
        static::boot();
        return static::$types[$key]['icon'] ?? null;
    }

    /**
     * The registered types: key => label, for the lists of the column form.
     *
     * @return array<string, string>
     */
    public static function labels(): array
    {
        static::boot();
        $out = [];
        foreach (array_keys(static::$types) as $key) {
            $out[$key] = static::label($key);
        }
        return $out;
    }

    /**
     * For the tests: forget what was registered (the classes stay given to CustomItem).
     */
    public static function reset(bool $booted = true): void
    {
        static::$types = [];
        // the tests: true = do not read the plugins again (only what the test registers)
        static::$booted = $booted;
    }
}
