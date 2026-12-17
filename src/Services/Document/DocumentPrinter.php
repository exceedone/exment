<?php

namespace Exceedone\Exment\Services\Document;

use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\DocumentIssuer;
use Exceedone\Exment\Model\DocumentLayout;

/**
 * Makes the document of a record from a layout, for the login user (forms without templates,
 * phase F3). The checks, before anything is drawn:
 *
 * 1. the feature document_layout is on;
 * 2. the layout is active (a draft: only a preview, by a person who may change the table);
 * 3. the record is of the table of the layout, and the user may see it;
 * 4. the definition is still right (a column may have been deleted since it was saved).
 *
 * Then the renderer reads the data as the user may see it (ExmentDocumentRecord), and refuses
 * the seal of an issuer to a user who may not use it (ExmentDocumentContext::maySeal).
 *
 * The font: a layout embeds a subset of the TrueType font of the setting
 * exment.document_layout.font_file (as Noto Sans JP or IPAex Gothic) unless its definition says
 * "font": "cid0jp" (no "font" is "embedded": the presets and the sales pack); without the setting,
 * the PDF uses the CID font (no font in the PDF), as "cid0jp" does.
 */
class DocumentPrinter
{
    /**
     * @param bool $preview a draft may be drawn, by a person who may change the table
     * @param array<string, mixed> $options for DocumentRenderer::pdf (font_file, font_dir, compress)
     * @throws DocumentRenderException
     */
    public static function pdf(DocumentLayout $layout, CustomValue $value, bool $preview = false, array $options = []): DocumentPdf
    {
        return static::inLanguageOf($layout, function () use ($layout, $value, $preview, $options) {
            [$definition, $context] = static::prepare($layout, $value, $preview);
            $options += [
                'font_file' => static::fontFile(static::documentLocale($definition)),
                'font_dir' => storage_path('app/document_fonts'),
            ];
            return DocumentRenderer::pdf($definition, $context, $options);
        });
    }

    /**
     * Drawn in the language of the document: the words printed (the headers, the notes, the
     * labels) and the long dates are of it, whoever looks at it. A refusal is for the person, not
     * for the document: its message is in the language of the person.
     *
     * @template T
     * @param \Closure(): T $draw
     * @return T
     * @throws DocumentRenderException
     */
    protected static function inLanguageOf(DocumentLayout $layout, \Closure $draw)
    {
        $before = app()->getLocale();
        app()->setLocale(static::documentLocale($layout->definitionArray()));
        try {
            return $draw();
        } catch (DocumentRenderException $e) {
            app()->setLocale($before);
            throw $e->inCurrentLanguage();
        } finally {
            app()->setLocale($before);
        }
    }

    /**
     * The language of the document (not of the person who looks at it: a Japanese quote previewed
     * by a Vietnamese user is still Japanese): the language of the layout when it has one, else the
     * language of the site (APP_LOCALE).
     *
     * @param array<mixed> $definition
     */
    public static function documentLocale(array $definition): string
    {
        $locale = $definition['locale'] ?? null;
        // a value the site does not know (a layout saved before the check, or written by hand): the site's
        return is_string($locale) && in_array($locale, DocumentLayoutSchema::allowedLocales(), true)
            ? $locale : \Exceedone\Exment\Model\Menu::siteLocale();
    }

    /**
     * The font of the language the document is made in: its own (font_files, as
     * EXMENT_DOCUMENT_FONT_FILE_VI), else the one of the language without its region (zh of zh_CN),
     * else the font of all (font_file).
     */
    public static function fontFile(string $locale): ?string
    {
        $files = (array) config('exment.document_layout.font_files', []);
        foreach ([$locale, strtok($locale, '_-')] as $key) {
            $file = $files[$key] ?? null;
            if (is_string($file) && trim($file) !== '') {
                return trim($file);
            }
        }
        $file = config('exment.document_layout.font_file');
        return is_string($file) && trim($file) !== '' ? trim($file) : null;
    }

    /**
     * The HTML the PDF is made of (the same checks).
     *
     * @throws DocumentRenderException
     */
    public static function html(DocumentLayout $layout, CustomValue $value, bool $preview = false): string
    {
        return static::inLanguageOf($layout, function () use ($layout, $value, $preview) {
            [$definition, $context] = static::prepare($layout, $value, $preview);
            return DocumentRenderer::html($definition, $context);
        });
    }

    /**
     * The summary of a document (the mail that sends it, the page where it is received; the same
     * checks).
     *
     * @return array{title: string, issuer: string, addressee: string, rows: array<int, array{label: string, value: string}>}
     * @throws DocumentRenderException
     */
    public static function summary(DocumentLayout $layout, CustomValue $value): array
    {
        [$definition, $context] = static::prepare($layout, $value, false);
        return DocumentRenderer::summary($definition, $context);
    }

    /**
     * Whether the layout draws an issuer that is not there (none registered yet, a code not
     * found, or one without a name): its document cannot be made (no_issuer). The data page says
     * so in place of the preview, which would otherwise open a tab with only the refusal.
     */
    public static function lacksIssuer(DocumentLayout $layout): bool
    {
        foreach (DocumentRenderer::issuerCodes($layout->definitionArray()) as $code) {
            if (!DocumentRenderer::hasIssuer(DocumentIssuer::findByCode($code))) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array{0: array<mixed>, 1: DocumentContext}
     * @throws DocumentRenderException
     */
    protected static function prepare(DocumentLayout $layout, CustomValue $value, bool $preview): array
    {
        if (!DocumentLayouts::enabled()) {
            throw new DocumentRenderException('feature_off');
        }
        $user = \Exment::user();
        if (!is_object($user)) {
            throw new DocumentRenderException('denied');
        }

        $table = $layout->customTable();
        if (!$table instanceof CustomTable || (int)$value->custom_table->id !== (int)$table->id) {
            throw new DocumentRenderException('wrong_table');
        }
        if (!$layout->isActive() && !($preview && $table->hasPermission(Permission::CUSTOM_TABLE))) {
            throw new DocumentRenderException('not_active');
        }
        // the record: only for a user who may see it
        if ($value->enableAccess() !== true) {
            throw new DocumentRenderException('denied');
        }

        $result = DocumentLayoutSchema::validateJson($layout->definition, new ExmentLayoutColumns());
        $definition = $result->definition();
        if (!$result->ok() || $definition === null) {
            throw new DocumentRenderException('invalid_layout', ['message' => implode(' / ', $result->messages())]);
        }
        return [$definition, new ExmentDocumentContext($value, $user)];
    }
}
