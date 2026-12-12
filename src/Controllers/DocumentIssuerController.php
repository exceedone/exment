<?php

namespace Exceedone\Exment\Controllers;

use ExmentAdminCore\Admin\Layout\Content;
use ExmentAdminCore\Admin\Widgets\Box;
use ExmentAdminCore\Admin\Widgets\Form as WidgetForm;
use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Form\Tools;
use Exceedone\Exment\Model\DocumentIssuer;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Services\Document\DocumentAutoValues;
use Exceedone\Exment\Services\Document\DocumentIssuerCheck;
use Exceedone\Exment\Services\Document\DocumentLayoutException;
use Exceedone\Exment\Services\Document\DocumentLayouts;
use Exceedone\Exment\Services\Features;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * The issuer printed on the documents (forms without templates, phase F4): the name, the address,
 * the registration number, the bank account, the logo and the seal, and who may print the seal.
 * At the top, what each kind of document still needs (DocumentIssuerCheck).
 *
 * Only the system administrators (Auth\Permission), and only while the feature document_layout is
 * used. The logo and the seal are kept as files of the type DOCUMENT_ISSUER, which only the
 * system administrators may open by their URL (FileController): the seal is not a public image.
 * One issuer (the default one) now; the code is kept so that a layout can name others later.
 */
class DocumentIssuerController extends AdminControllerBase
{
    public const URI = 'document_issuer';

    /** the images: PNG or JPEG (the ones the renderer draws), 2 MB at most */
    public const IMAGE_RULES = ['nullable', 'file', 'mimes:png,jpg,jpeg', 'max:2048'];

    public function __construct()
    {
        $this->setPageInfo(exmtrans('document_layout.issuer.header'), exmtrans('document_layout.issuer.header'), exmtrans('document_layout.issuer.description'), 'fa-address-card');
    }

    /**
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        static::denyUnlessUsed($request);
        $this->AdminContent($content);

        $issuer = DocumentIssuer::findByCode(null);
        $content->row(new Box(exmtrans('document_layout.issuer.check_header'), static::checkHtml($issuer)));

        $box = new Box(exmtrans('document_layout.issuer.header'), $this->form($issuer));
        $box->tools(new Tools\SystemChangePageMenu());
        $content->row($box);
        return $content;
    }

    /**
     * @return \Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector
     */
    public function post(Request $request)
    {
        static::denyUnlessUsed($request);
        $issuer = DocumentIssuer::findByCode(null);

        $validator = \Validator::make($request->all(), [
            'logo' => static::IMAGE_RULES,
            'seal' => static::IMAGE_RULES,
        ], [], [
            'logo' => exmtrans('document_layout.issuer.logo'),
            'seal' => exmtrans('document_layout.issuer.seal'),
        ]);
        if ($validator->fails()) {
            return back()->withInput()->withErrors($validator);
        }

        $attributes = [];
        foreach (['name', 'postal_code', 'address', 'tel', 'fax', 'email', 'registration_number', 'bank_account'] as $key) {
            $value = $request->input($key);
            $attributes[$key] = is_string($value) ? trim($value) : null;
        }
        $term = $request->input('payment_term');
        $attributes['payment_term'] = is_string($term) && $term !== '' ? $term : null;
        $groups = $request->input('seal_role_groups');
        $attributes['seal_role_groups'] = array_values(array_filter(is_array($groups) ? $groups : [], fn ($id) => is_string($id) && ctype_digit($id)));

        DB::beginTransaction();
        $stored = [];
        try {
            foreach (['logo', 'seal'] as $key) {
                $file = $request->file($key);
                if ($file instanceof UploadedFile) {
                    $saved = ExmentFile::storeAs(FileType::DOCUMENT_ISSUER, $file, 'document_issuer', $key . '.' . strtolower($file->getClientOriginalExtension() ?: 'png'));
                    $stored[] = $saved;
                    $attributes["{$key}_file_uuid"] = $saved->uuid;
                } elseif (boolval($request->input("{$key}_remove"))) {
                    $attributes["{$key}_file_uuid"] = null;
                }
            }
            $old = isset($issuer) ? ['logo' => $issuer->logo_file_uuid, 'seal' => $issuer->seal_file_uuid] : [];
            $issuer = DocumentLayouts::saveIssuer($attributes, $issuer);
            DB::commit();
        } catch (DocumentLayoutException $e) {
            DB::rollBack();
            static::removeFiles($stored);
            $errors = [];
            foreach ($e->errors() as $error) {
                $errors[$error['path'] === '' ? 'name' : $error['path']][] = $error['message'];
            }
            return back()->withInput()->withErrors($errors === [] ? ['name' => $e->getMessage()] : $errors);
        } catch (\Throwable $e) {
            DB::rollBack();
            static::removeFiles($stored);
            throw $e;
        }

        // the images replaced or removed: their files go
        foreach ($old as $key => $uuid) {
            if (isset($uuid) && $uuid !== $issuer->{"{$key}_file_uuid"}) {
                $file = DocumentIssuer::exmentFile($uuid);
                if (isset($file) && (string)$file->file_type === FileType::DOCUMENT_ISSUER) {
                    static::removeFiles([$file]);
                }
            }
        }

        admin_toastr(trans('admin.save_succeeded'));
        return redirect(admin_url(static::URI));
    }

    protected function form(?DocumentIssuer $issuer): WidgetForm
    {
        $values = isset($issuer) ? $issuer->only(['name', 'postal_code', 'address', 'tel', 'fax', 'email', 'registration_number', 'bank_account']) : [];
        $values['seal_role_groups'] = isset($issuer) ? (array)array_get((array)($issuer->options ?? []), 'seal_role_groups', []) : [];
        $values['payment_term'] = isset($issuer) ? array_get((array)($issuer->options ?? []), 'payment_term') : null;
        $form = new WidgetForm($values);
        $form->disableReset();
        $form->action(admin_url(static::URI));
        $form->attribute(['enctype' => 'multipart/form-data']);

        $form->descriptionHtml(esc_html(exmtrans('document_layout.issuer.help')));

        $form->exmheader(exmtrans('document_layout.issuer.company_header'))->hr();
        $form->text('name', exmtrans('document_layout.issuer.name'))->required()->rules(['max:200']);
        $form->text('postal_code', exmtrans('document_layout.issuer.postal_code'))->rules(['nullable', 'max:16']);
        $form->text('address', exmtrans('document_layout.issuer.address'))->rules(['nullable', 'max:500']);
        $form->text('tel', exmtrans('document_layout.issuer.tel'))->rules(['nullable', 'max:32']);
        $form->text('fax', exmtrans('document_layout.issuer.fax'))->rules(['nullable', 'max:32']);
        $form->email('email', exmtrans('document_layout.issuer.email'))->rules(['nullable', 'max:255']);

        $form->exmheader(exmtrans('document_layout.issuer.invoice_header'))->hr();
        $form->text('registration_number', exmtrans('document_layout.issuer.registration_number'))
            ->rules(['nullable', 'regex:' . DocumentIssuer::REGISTRATION_NUMBER_PATTERN])
            ->attribute(['placeholder' => 'T1234567890123', 'maxlength' => 14])
            ->help(exmtrans('document_layout.issuer.help_registration_number'));
        $form->textarea('bank_account', exmtrans('document_layout.issuer.bank_account'))
            ->rows(3)->rules(['nullable', 'max:2000'])
            ->help(exmtrans('document_layout.issuer.help_bank_account'));
        $terms = [];
        foreach (DocumentAutoValues::TERMS as $term) {
            $terms[$term] = exmtrans("document_layout.issuer.payment_terms.{$term}");
        }
        $form->select('payment_term', exmtrans('document_layout.issuer.payment_term'))
            ->options($terms)
            ->default(DocumentAutoValues::DEFAULT_TERM)
            ->rules(['nullable', 'in:' . implode(',', DocumentAutoValues::TERMS)])
            ->help(exmtrans('document_layout.issuer.help_payment_term'));

        $form->exmheader(exmtrans('document_layout.issuer.images_header'))->hr();
        $form->descriptionHtml(esc_html(exmtrans('document_layout.issuer.help_images')));
        foreach (['logo', 'seal'] as $key) {
            $form->file($key, exmtrans("document_layout.issuer.{$key}"))
                ->attribute(['accept' => 'image/png,image/jpeg'])
                ->help(exmtrans('document_layout.issuer.help_' . $key));
            // the image kept now, under its own field, and the switch that removes it
            $file = isset($issuer) ? DocumentIssuer::exmentFile($issuer->{"{$key}_file_uuid"}) : null;
            if (isset($file)) {
                $form->descriptionHtml('<p>' . esc_html(exmtrans("document_layout.issuer.{$key}")) . ': '
                    . '<a href="' . esc_html(admin_urls('files', $file->uuid)) . '" target="_blank" rel="noopener">' . esc_html(strval($file->filename)) . '</a></p>');
                $form->switchbool("{$key}_remove", exmtrans('document_layout.issuer.remove', ['name' => exmtrans("document_layout.issuer.{$key}")]))->default('0');
            }
        }
        $form->multipleSelect('seal_role_groups', exmtrans('document_layout.issuer.seal_role_groups'))
            ->options(fn () => RoleGroup::all()->pluck('role_group_view_name', 'id'))
            ->help(exmtrans('document_layout.issuer.help_seal_role_groups'));

        return $form;
    }

    /**
     * What each kind of document still needs: a row for each kind, a check or the missing items.
     */
    public static function checkHtml(?DocumentIssuer $issuer): string
    {
        $rows = '';
        foreach (DocumentIssuerCheck::KINDS as $kind) {
            $missing = DocumentIssuerCheck::missing($issuer, $kind);
            $state = $missing === []
                ? '<span class="text-success"><i class="fa fa-check"></i> ' . esc_html(exmtrans('document_layout.issuer.check_ok')) . '</span>'
                : '<span class="text-warning"><i class="fa fa-exclamation-triangle"></i> '
                    . esc_html(exmtrans('document_layout.issuer.check_missing', ['items' => implode(exmtrans('common.separate_word'), array_map(fn ($key) => exmtrans("document_layout.issuer.{$key}"), $missing))]))
                    . '</span>';
            $rows .= '<tr data-document-kind="' . esc_html($kind) . '" data-missing="' . esc_html(implode(',', $missing)) . '"><th>'
                . esc_html(exmtrans("document_layout.kinds.{$kind}")) . '</th><td>' . $state . '</td></tr>';
        }
        return '<p>' . esc_html(exmtrans('document_layout.issuer.check_help')) . '</p>'
            . '<table class="table table-condensed" id="document-issuer-check"><tbody>' . $rows . '</tbody></table>';
    }

    /**
     * Not found while the feature is off.
     */
    protected static function denyUnlessUsed(Request $request): void
    {
        if (!DocumentLayouts::enabled()) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(Features::deny(DocumentLayouts::FEATURE, $request));
        }
    }

    /**
     * @param array<int, ExmentFile> $files
     */
    protected static function removeFiles(array $files): void
    {
        foreach ($files as $file) {
            try {
                \Storage::disk(config('admin.upload.disk'))->delete($file->path);
                $file->delete();
            } catch (\Throwable $e) {
                \Log::warning('document_issuer: a file was not removed: ' . $e->getMessage());
            }
        }
    }
}
