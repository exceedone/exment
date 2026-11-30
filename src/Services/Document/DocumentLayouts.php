<?php

namespace Exceedone\Exment\Services\Document;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\DocumentIssuer;
use Exceedone\Exment\Model\DocumentLayout;
use Exceedone\Exment\Services\Features;

/**
 * Saving the layouts of the documents and their issuers (forms without templates).
 *
 * - The feature document_layout is off until a system administrator turns it on. While it is
 *   off, nothing here saves or changes anything (the data already saved is kept).
 * - A layout is always saved as a draft: saving a layout that was active makes it a draft
 *   again. A draft has no button on the data.
 * - Only a person makes a layout active (activate(), called from the screen by the user who
 *   pushes the button). Claude (MCP) saves drafts only: its tools never call activate().
 * - The definition is checked (DocumentLayoutSchema) when it is saved and again when it is made
 *   active (a column may have been deleted in between).
 */
class DocumentLayouts
{
    public const FEATURE = 'document_layout';

    public static function enabled(): bool
    {
        return Features::enabled(self::FEATURE);
    }

    /**
     * Save a layout as a draft (a new one, or $layout).
     *
     * @param array<string, mixed> $attributes name, definition (a JSON text or an array), button_label
     * @param string $source who saves it: screen, import, mcp (DocumentLayout::SOURCES)
     * @param LayoutColumns|null $columns the tables and columns (null: the ones of the site)
     * @throws DocumentLayoutException the feature is off, or the values are wrong
     */
    public static function saveDraft(array $attributes, string $source = DocumentLayout::SOURCE_SCREEN, ?DocumentLayout $layout = null, ?LayoutColumns $columns = null): DocumentLayout
    {
        static::ensureEnabled();
        if (!in_array($source, DocumentLayout::SOURCES, true)) {
            throw new \InvalidArgumentException("Unknown source: {$source}");
        }
        $columns ??= new ExmentLayoutColumns();

        $errors = [];
        $name = $attributes['name'] ?? null;
        if (!is_string($name) || trim($name) === '') {
            $errors[] = DocumentLayoutSchema::makeError('name', null, 'required', ['key' => 'name']);
        } elseif (mb_strlen($name) > 100) {
            $errors[] = DocumentLayoutSchema::makeError('name', null, 'too_long', ['max' => '100']);
        }
        $buttonLabel = $attributes['button_label'] ?? null;
        if (isset($buttonLabel) && (!is_string($buttonLabel) || mb_strlen($buttonLabel) > 100)) {
            $errors[] = DocumentLayoutSchema::makeError('button_label', null, 'too_long', ['max' => '100']);
        }

        $definition = $attributes['definition'] ?? null;
        if (is_string($definition)) {
            $result = DocumentLayoutSchema::validateJson($definition, $columns);
            $text = $definition;
        } elseif (is_array($definition)) {
            $result = DocumentLayoutSchema::validate($definition, $columns);
            $text = json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '';
        } else {
            $result = LayoutValidation::failed([DocumentLayoutSchema::makeError('', null, 'required', ['key' => 'definition'])]);
            $text = '';
        }
        $errors = array_merge($errors, $result->errors());

        $table = null;
        if ($result->ok()) {
            $table = CustomTable::getEloquent(array_get($result->definition() ?? [], 'table'));
            if (!$table instanceof CustomTable) {
                $errors[] = DocumentLayoutSchema::makeError('table', null, 'unknown_table', ['table' => strval(array_get($result->definition() ?? [], 'table'))]);
            } elseif (isset($layout) && $layout->exists && $layout->custom_table_id !== $table->id) {
                // a layout stays on its table (its buttons, its documents); make another one
                $errors[] = DocumentLayoutSchema::makeError('table', null, 'table_changed', []);
            }
        }
        if ($errors !== [] || !$table instanceof CustomTable) {
            throw DocumentLayoutException::invalid($errors);
        }

        $layout ??= new DocumentLayout();
        $userId = \Exment::getUserId();
        if (!$layout->exists) {
            $layout->uuid = make_uuid();
            $layout->created_user_id = is_numeric($userId) ? (int)$userId : null;
        }
        $layout->name = trim((string)$name);
        $layout->custom_table_id = (int)$table->id;
        $layout->definition = $text;
        $layout->button_label = is_string($buttonLabel) && $buttonLabel !== '' ? $buttonLabel : null;
        $layout->source = $source;
        $layout->status = DocumentLayout::STATUS_DRAFT;
        $layout->activated_user_id = null;
        $layout->activated_at = null;
        $layout->updated_user_id = is_numeric($userId) ? (int)$userId : null;
        $layout->save();

        return $layout;
    }

    /**
     * Make a layout active: its button shows on the data. Called only for a person who pushes
     * the button on the screen (never by Claude / MCP).
     *
     * @param mixed $user the login user who makes it active
     * @throws DocumentLayoutException the feature is off, or the definition is not right any more
     */
    public static function activate(DocumentLayout $layout, $user, ?LayoutColumns $columns = null): DocumentLayout
    {
        static::ensureEnabled();
        if (!is_object($user) || !method_exists($user, 'getUserId')) {
            throw new \InvalidArgumentException('A layout is made active by a person (a login user).');
        }
        $result = DocumentLayoutSchema::validateJson($layout->definition, $columns ?? new ExmentLayoutColumns());
        if (!$result->ok()) {
            throw DocumentLayoutException::invalid($result->errors());
        }

        $userId = $user->getUserId();
        $layout->status = DocumentLayout::STATUS_ACTIVE;
        $layout->activated_user_id = is_numeric($userId) ? (int)$userId : null;
        $layout->activated_at = now();
        $layout->save();
        return $layout;
    }

    /**
     * Make a layout a draft again (its button goes away).
     */
    public static function deactivate(DocumentLayout $layout): DocumentLayout
    {
        static::ensureEnabled();
        $layout->status = DocumentLayout::STATUS_DRAFT;
        $layout->save();
        return $layout;
    }

    /**
     * Save an issuer (a new one, or $issuer). The first issuer is the default one.
     *
     * @param array<string, mixed> $attributes code, name, postal_code, address, tel, fax, email,
     *   registration_number, bank_account, logo_file_uuid, seal_file_uuid, is_default, order,
     *   seal_role_groups (the role groups who may print the seal; none: the system administrators only)
     * @throws DocumentLayoutException the feature is off, or the values are wrong
     */
    public static function saveIssuer(array $attributes, ?DocumentIssuer $issuer = null): DocumentIssuer
    {
        static::ensureEnabled();

        $texts = ['name' => 200, 'postal_code' => 16, 'address' => 500, 'tel' => 32, 'fax' => 32, 'email' => 255, 'bank_account' => 2000];
        $allowed = array_merge(['code'], array_keys($texts), ['registration_number', 'logo_file_uuid', 'seal_file_uuid', 'seal_role_groups', 'is_default', 'order', 'payment_term']);
        $errors = [];
        foreach (array_diff(array_keys($attributes), $allowed) as $key) {
            $errors[] = DocumentLayoutSchema::makeError((string)$key, null, 'unknown_key', ['key' => (string)$key, 'allowed' => implode(', ', $allowed)]);
        }

        $code = $attributes['code'] ?? ($issuer->code ?? DocumentIssuer::DEFAULT_CODE);
        if (!is_string($code) || preg_match(DocumentLayoutSchema::CODE_PATTERN, $code) !== 1) {
            $errors[] = DocumentLayoutSchema::makeError('code', null, 'code', []);
        } elseif (DocumentIssuer::query()->where('code', $code)->when(isset($issuer->id), fn ($query) => $query->where('id', '!=', $issuer->id))->exists()) {
            $errors[] = DocumentLayoutSchema::makeError('code', null, 'code_used', ['code' => $code]);
        }

        // a new issuer: all the values; an issuer saved before: the values given (the others are kept)
        $isNew = !isset($issuer) || !$issuer->exists;
        $given = fn (string $key) => $isNew || array_key_exists($key, $attributes);

        $values = [];
        foreach ($texts as $key => $max) {
            if (!$given($key)) {
                continue;
            }
            $value = $attributes[$key] ?? null;
            if ($value !== null && !is_string($value)) {
                $errors[] = DocumentLayoutSchema::makeError($key, null, 'type', ['expected' => 'string']);
                continue;
            }
            if ($value !== null && mb_strlen($value) > $max) {
                $errors[] = DocumentLayoutSchema::makeError($key, null, 'too_long', ['max' => (string)$max]);
            }
            $values[$key] = $value === '' ? null : $value;
        }
        if ($given('name') && !isset($values['name'])) {
            $errors[] = DocumentLayoutSchema::makeError('name', null, 'required', ['key' => 'name']);
        }

        if ($given('registration_number')) {
            $number = $attributes['registration_number'] ?? null;
            if ($number !== null && $number !== '' && (!is_string($number) || preg_match(DocumentIssuer::REGISTRATION_NUMBER_PATTERN, $number) !== 1)) {
                $errors[] = DocumentLayoutSchema::makeError('registration_number', null, 'registration_number', []);
            }
            $values['registration_number'] = is_string($number) && $number !== '' ? $number : null;
        }

        // the logo and the seal: files of Exment only
        foreach (['logo_file_uuid', 'seal_file_uuid'] as $key) {
            if (!$given($key)) {
                continue;
            }
            $uuid = $attributes[$key] ?? null;
            if ($uuid === null || $uuid === '') {
                $values[$key] = null;
                continue;
            }
            if (!is_string($uuid) || DocumentIssuer::exmentFile($uuid) === null) {
                $errors[] = DocumentLayoutSchema::makeError($key, null, 'not_exment_file', []);
                continue;
            }
            $values[$key] = $uuid;
        }

        // who may print the seal: the role groups (none: the system administrators only)
        $sealGroups = null;
        if (array_key_exists('seal_role_groups', $attributes)) {
            $groups = $attributes['seal_role_groups'] ?? [];
            if (!is_array($groups) || array_filter($groups, fn ($id) => !is_int($id) && !(is_string($id) && ctype_digit($id))) !== []) {
                $errors[] = DocumentLayoutSchema::makeError('seal_role_groups', null, 'type', ['expected' => 'list of role group ids']);
            } else {
                $sealGroups = array_values(array_unique(array_map('intval', $groups)));
            }
        }

        // the payment term of the invoices (their due date when it is empty: DocumentAutoValues)
        $term = null;
        if (array_key_exists('payment_term', $attributes)) {
            $term = $attributes['payment_term'];
            if ($term !== null && $term !== '' && (!is_string($term) || !in_array($term, DocumentAutoValues::TERMS, true))) {
                $errors[] = DocumentLayoutSchema::makeError('payment_term', null, 'enum', ['allowed' => implode(', ', DocumentAutoValues::TERMS)]);
            }
        }

        if ($errors !== [] || !is_string($code)) {
            throw DocumentLayoutException::invalid($errors);
        }

        $issuer ??= new DocumentIssuer();
        $userId = \Exment::getUserId();
        if (!$issuer->exists) {
            $issuer->created_user_id = is_numeric($userId) ? (int)$userId : null;
        }
        $issuer->fill($values);
        $issuer->code = $code;
        if (isset($sealGroups)) {
            $issuer->options = array_merge((array)($issuer->options ?? []), ['seal_role_groups' => $sealGroups]);
        }
        if (array_key_exists('payment_term', $attributes)) {
            $issuer->options = array_merge((array)($issuer->options ?? []), ['payment_term' => is_string($term) && $term !== '' ? $term : null]);
        }
        $issuer->order = is_int($attributes['order'] ?? null) ? $attributes['order'] : ($issuer->order ?? 0);
        $isFirst = !DocumentIssuer::query()->when($issuer->exists, fn ($query) => $query->where('id', '!=', $issuer->id))->exists();
        $issuer->is_default = $isFirst || (bool)($attributes['is_default'] ?? $issuer->is_default ?? false);
        $issuer->updated_user_id = is_numeric($userId) ? (int)$userId : null;
        $issuer->save();

        // one default issuer
        if ($issuer->is_default) {
            DocumentIssuer::query()->where('id', '!=', $issuer->id)->where('is_default', true)->update(['is_default' => false]);
        }
        return $issuer;
    }

    /**
     * @throws DocumentLayoutException the feature is off
     */
    protected static function ensureEnabled(): void
    {
        if (!static::enabled()) {
            throw DocumentLayoutException::featureOff();
        }
    }
}
