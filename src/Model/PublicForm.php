<?php

namespace Exceedone\Exment\Model;

use ExmentAdminCore\Admin\Form;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Enums\FormColumnType;
use Exceedone\Exment\Enums\NotifyTrigger;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Form\PublicContent;
use Exceedone\Exment\DataItems\Show\PublicFormShow;
use Exceedone\Exment\DataItems\Form\PublicFormForm;
use Exceedone\Exment\Form\Field\ReCaptcha;
use Exceedone\Exment\Enums\SystemTableName;

/**
 * @phpstan-consistent-constructor
 * @property mixed $uuid
 * @property mixed $public_form_view_name
 * @property mixed $options
 * @property mixed $notify_error
 * @property mixed $notify_complete_user
 * @property mixed $notify_complete_admin
 * @property mixed $custom_form_id
 * @property mixed $custom_form
 * @property mixed $active_flg
 * @property mixed $proxy_user_id
 * @method static int count($columns = '*')
 * @method static \Illuminate\Database\Query\Builder orderBy($column, $direction = 'asc')
 */
class PublicForm extends ModelBase
{
    use Traits\UseRequestSessionTrait;
    use Traits\ClearCacheTrait;
    use Traits\AutoUuidTrait;
    use Traits\DatabaseJsonOptionTrait;
    use Traits\PublicFormInputTrait;
    use Traits\TemplateTrait;
    use Traits\UniqueKeyCustomColumnTrait;

    protected $casts = ['options' => 'json'];


    // @phpstan-ignore-next-line
    public static $templateItems = [
        'excepts' => [
            'custom_form_id', 'proxy_user_id', 'uuid', 'active_flg', 'public_form_view_name', 'options.analytics_tag', 'options.use_recaptcha', 'options.header_logo','options.plugin_css','options.plugin_js',
        ],
    ];



    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<CustomForm, $this>
     */
    public function custom_form()
    {
        return $this->belongsTo(CustomForm::class, 'custom_form_id');
    }


    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasOneOrMany<Notify, $this, Notify|null>
     */
    public function notify_complete_admin()
    {
        return $this->hasOne(Notify::class, 'target_id')
            ->where('notify_trigger', NotifyTrigger::PUBLIC_FORM_COMPLETE_ADMIN)
            ->where('active_flg', 1);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasOneOrMany<Notify, $this, Notify|null>
     */
    public function notify_complete_user()
    {
        return $this->hasOne(Notify::class, 'target_id')
            ->where('notify_trigger', NotifyTrigger::PUBLIC_FORM_COMPLETE_USER)
            ->where('active_flg', 1);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasOneOrMany<Notify, $this, Notify|null>
     */
    public function notify_error()
    {
        return $this->hasOne(Notify::class, 'target_id')
            ->where('notify_trigger', NotifyTrigger::PUBLIC_FORM_ERROR)
            ->where('active_flg', 1);
    }


    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany<Notify, $this>
     */
    public function notify_all()
    {
        return $this->hasMany(Notify::class, 'target_id')
            ->whereIn('notify_trigger', NotifyTrigger::PUBLIC_FORMS());
    }


    // @phpstan-ignore-next-line
    public function deletingChildren()
    {
        $this->notify_all()->delete();
    }


    // @phpstan-ignore-next-line
    public function getCustomFormCacheAttribute()
    {
        return CustomForm::getEloquent($this->custom_form_id);
    }


    // @phpstan-ignore-next-line
    public function getCustomTableCacheAttribute()
    {
        $custom_form = $this->custom_form_cache;
        if (!$custom_form) {
            return null;
        }
        return $custom_form->custom_table_cache;
    }


    protected static function boot()
    {
        parent::boot();

        static::deleting(function ($model) {
            $model->deletingChildren();
        });

        static::creating(function ($model) {
            if (is_null($model->proxy_user_id)) {
                $model->proxy_user_id = \Exment::getUserId();
            }
        });

        // demo mode: the custom CSS and JavaScript keep their old value
        static::saving(function ($model) {
            \Exceedone\Exment\Services\DemoMode::keepPublicFormScripts($model);
        });

        static::saved(function ($model) {
            $model->toggleNotify();
        });
    }


    /**
     * Get form base path
     *
     * @return string
     */

    // @phpstan-ignore-next-line
    public function getBasePath(...$pass_array): string
    {
        // the old place, or the new one under the public prefix (ISS03105, Site\PublicFormPaths)
        return url_join(\Exceedone\Exment\Services\Site\PublicFormPaths::base(), $this->uuid, ...$pass_array);
    }

    /**
     * Get form url
     *
     * @return string
     */

    // @phpstan-ignore-next-line
    public function getUrl(...$pass_array): string
    {
        return asset_urls($this->getBasePath(...$pass_array));
    }


    /**
     * The values of the URL the form was opened with (value_<column>), when the form uses them as
     * defaults ("use URL values as defaults"), as a query string for the addresses the form sends
     * to: the values are read from the URL again when the record is saved (the read-only columns
     * take them, not the values sent). '' otherwise.
     */
    public function getDefaultQuery(): string
    {
        if (!boolval($this->getOption('use_default_query'))) {
            return '';
        }
        $query = [];
        foreach (request()->query() as $key => $value) {
            // a list is for a column with several values (value_x[]=1&value_x[]=2)
            $isList = is_array($value) && count(array_filter($value, 'is_string')) === count($value);
            if (is_string($key) && strpos($key, 'value_') === 0 && (is_string($value) || $isList)) {
                $query[$key] = $value;
            }
        }
        return count($query) > 0 ? '?' . http_build_query($query) : '';
    }

    /**
     * Get form api url
     *
     * @return string
     */
    public function getApiUrl(): string
    {
        return asset_urls(config('exment.publicformapi_route_prefix', 'publicformapi'), $this->uuid);
    }


    /**
     * Get key's uuid by request
     *
     * @return string|null
     */
    public static function getUuidByRequest(): ?string
    {
        // a page of a form, at the old place or at the new one (ISS03105)
        $key = \Exceedone\Exment\Services\Site\PublicFormPaths::keyOfPath(request()->decodedPath());
        if ($key !== null) {
            return $key;
        }

        $segments = request()->segments();
        if (count($segments) < 2) {
            return null;
        }

        if ($segments[0] !== config('exment.publicformapi_route_prefix', 'publicformapi')) {
            return null;
        }

        return $segments[1];
    }

    /**
     * Get from by uuid
     *
     * @return PublicForm|null
     */

    // @phpstan-ignore-next-line
    public static function getPublicFormByUuid($uuid, bool $skipCheckActiveEtc = false): ?PublicForm
    {
        if (!$uuid) {
            return null;
        }

        $model = PublicForm::findByUuid($uuid);
        if (!$model) {
            return null;
        }

        if ($skipCheckActiveEtc) {
            return $model;
        }

        if (!boolval($model->active_flg)) {
            return null;
        }

        if (is_nullorempty($model->proxy_user_id)) {
            return null;
        }

        $user = getModelName(SystemTableName::USER)::find($model->proxy_user_id);
        if (!$user) {
            return null;
        }

        // check daterange
        $now = Carbon::now();
        $start = $model->getOption('validity_period_start');
        if (!is_nullorempty($start) && Carbon::parse($start)->gt($now)) {
            return null;
        }

        $end = $model->getOption('validity_period_end');
        if (!is_nullorempty($end) && Carbon::parse($end)->lt($now)) {
            return null;
        }

        return $model;
    }


    /**
     * Get from by uuid
     *
     * @return PublicForm|null
     */
    public static function getPublicFormByRequest(): ?PublicForm
    {
        $uuid = static::getUuidByRequest();
        return static::getPublicFormByUuid($uuid);
    }


    /**
     * Get list of tables used.
     * Ex:
     *     "Contact" form contains "select_table" column "client" and "product", return these custom table.
     *
     * @return Collection
     */

    // @phpstan-ignore-next-line
    public function getListOfTablesUsed(): Collection
    {
        $result = collect();
        foreach ($this->custom_form->custom_form_blocks as $custom_form_block) {
            if (!$custom_form_block->available) {
                continue;
            }

            // if  FormBlockType is n:n, set target table
            if ($custom_form_block->form_block_type == FormBlockType::MANY_TO_MANY) {
                $result->push($custom_form_block->target_table_cache);
                continue;
            }

            foreach ($custom_form_block->custom_form_columns as $custom_form_column) {
                $custom_column = $custom_form_column->custom_column_cache;
                if (!$custom_column) {
                    continue;
                }

                $select_target_table = $custom_column->select_target_table;
                if (!$select_target_table) {
                    continue;
                }

                $result->push($select_target_table);
            }
        }

        // check parent relation
        $parent_relation = CustomRelation::getRelationByChild($this->custom_table_cache);
        if ($parent_relation) {
            $result->push($parent_relation->parent_custom_table_cache);
        }

        return $result->unique();
    }

    /**
     * Get form
     *
     * @param Request $request
     * @param CustomValue|null $custom_value
     * @param array $options
     * @return Form|null
     */

    // @phpstan-ignore-next-line
    public function getForm(Request $request, ?CustomValue $custom_value = null, array $options = [])
    {
        $options = array_merge([
            'setRecaptcha' => true,
            'asConfirm' => false,
        ], $options);
        $setRecaptcha = $options['setRecaptcha'];


        // set footer as PublicFormFooter
        \ExmentAdminCore\Admin\Form\Builder::$footerClassName = \Exceedone\Exment\Form\PublicFormFooter::class;

        $custom_form = $this->custom_form;
        if (!$custom_form) {
            return null;
        }
        $public_form = PublicFormForm::getItem($this->custom_table_cache, $this->custom_form_cache)
        ->setPublicForm($this)
        ->setAsConfirm($options['asConfirm'])
        ->setEnableDefaultQuery(boolval($this->getOption('use_default_query')));

        $form = $public_form->form()
            ->renderException(function ($ex) {
                return $this->showError($ex, true);
            })
            ->disablePjax()
            ->setView('exment::public-form.form')
            ->setAction($this->getUrl())
            ->setClass('block_custom_value_form')
        ;
        // Form::disablePjax() only sets the flag of the builder: the attribute of the form stays, and
        // the submit handler of pjax (open-admin.js) then looks for a #pjax-container that the public
        // form page does not have. It throws, and the browser posts the form itself.
        $form->removeAttribute('pjax-container');

        if ($custom_value) {
            $form->replicate($custom_value);
        }

        // get footer
        $footer = $form->builder()->getFooter();
        // Google recaptcha
        if ($setRecaptcha && static::isEnableRecaptcha() && boolval($this->getOption('use_recaptcha', false))) {
            $version = static::recaptchaVersion();
            if ($version == 'v2') {
                $footer->useRecaptchaV2();
                $form->pushField(new ReCaptcha());
            } elseif ($version == 'v3') {
                $footer->useRecaptchaV3();
                $form->pushField(new ReCaptcha());
            }
        }

        $form->submitLabel(boolval($this->getOption('use_confirm')) ? exmtrans('custom_form_public.confirm_label') : trans('admin.submit'));
        $form->hidden('formkey')->default($this->uuid);
        $form->hidden('publicformapi')->default(config('exment.publicformapi_route_prefix', 'publicformapi'));
        $form->hidden('rooturi')->default(asset(''));

        $form->ignore('formkey');
        $form->ignore('publicformapi');
        $form->ignore('rooturi');

        // Set custom css and js
        \Exceedone\Exment\Middleware\BootstrapPublicForm::setPublicFormCssJs($this);

        return $form;
    }

    /**
     * Get show
     *
     * @param Request $request
     * @param CustomValue|Model $custom_value
     * @param array $inputs
     * @return mixed|null
     * @throws \Throwable
     */

    // @phpstan-ignore-next-line
    public function getShow(Request $request, CustomValue|Model $custom_value, array $inputs = [])
    {
        $custom_form = $this->custom_form;
        if (!$custom_form) {
            return null;
        }

        $show_item = PublicFormShow::getItem($custom_value->custom_table, $custom_form)
            ->custom_value($custom_value)
            ->setPublicForm($this);

        $show = $show_item
            ->createShowForm();

        $child_items = $show_item->getChildRelationShows($inputs, $show);

        $show->renderException(function ($ex) {
            return $this->showError($ex, true);
        })
            ->setAction(url_join($this->getUrl(), 'create') . $this->getDefaultQuery())
            ->setBackAction($this->getUrl())
            ->setConfirmTitle(replaceTextFromFormat($this->getOption('confirm_title'), $custom_value))
            ->setConfirmText(replaceTextFromFormat($this->getOption('confirm_text'), $custom_value))
            ->setChildRelationShows($child_items);
        ;

        // Set custom css and js
        \Exceedone\Exment\Middleware\BootstrapPublicForm::setPublicFormCssJs($this);

        return $show;
    }

    /**
     * getCompleteView
     *
     * @param Request $request
     * @param CustomValue $custom_value
     * @return \Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View
     */
    public function getCompleteView(Request $request, CustomValue $custom_value)
    {
        // create link
        $text = $this->getOption('complete_link_text');
        if (($url = $this->getOption('complete_link_url'))) {
            $link = view('exment::tools.link', [
                'href' => $url,
                'label' => $text ?? $url,
            ]);
        }

        // Set custom css and js
        \Exceedone\Exment\Middleware\BootstrapPublicForm::setPublicFormCssJs($this);

        return view('exment::public-form.complete', [
            'model' => $custom_value,
            'complete_title' => replaceTextFromFormat($this->getOption('complete_title'), $custom_value),
            'complete_text' => replaceTextFromFormat($this->getOption('complete_text'), $custom_value),
            'link' => $link ?? null,
        ]);
    }

    /**
     * getErrorView
     *
     * @param Request $request
     * @return \Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View
     */
    public function getErrorView(Request $request)
    {
        // create link
        $text = $this->getOption('error_link_text');
        if (($url = $this->getOption('error_link_url'))) {
            $link = view('exment::tools.link', [
                'href' => $url,
                'label' => $text ?? $url,
            ]);
        }

        // Set custom css and js
        \Exceedone\Exment\Middleware\BootstrapPublicForm::setPublicFormCssJs($this);

        return view('exment::public-form.error', [
            'error_title' => $this->getOption('error_title'),
            'error_text' => $this->getOption('error_text'),
            'link' => $link ?? null,
        ]);
    }

    /**
     * Show error page and notify
     *
     * @param $ex
     * @param $asInner
     * @param array|null $data
     * @return PublicContent|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View
     * @throws \Throwable
     */

    // @phpstan-ignore-next-line
    public function showError($ex, $asInner = false, ?array $data = null)
    {
        try {
            \Log::error($ex);

            try {
                if (!is_null($notify = $this->notify_error)) {
                    $prms = array_merge([
                        'error:message' => $ex->getMessage(),
                        'error:stacktrace' => $ex->getTraceAsString(),
                    ], $this->getNotifyParams(null, null, $data));

                    $notify->notifyUser(null, [
                        'custom_table' => $this->custom_table_cache,
                        'prms' => $prms,
                    ]);
                }
            } catch (\Exception $ex) {
                \Log::error($ex);
            }

            $view = $this->getErrorView(request());
            if ($asInner) {
                return $view;
            }
            $content = new PublicContent();
            $this->setContentOption($content);
            $content->row($view);

            return $content;
        } catch (\Exception $ex) {
            throw $ex;
        } catch (\Throwable $ex) {
            throw $ex;
        }
    }



    // @phpstan-ignore-next-line
    public function getNotifyParams(?CustomValue $custom_value = null, ?array $relationInputs = null, ?array $data = null)
    {
        return [
            'publicform:public_form_view_name' => $this->public_form_view_name,
            'publicform:inputs' => $this->getInputValueText($custom_value, $relationInputs, $data),
        ];
    }

    /**
     * Get input values text. Contains label and input text.
     *
     * @param CustomValue|null $custom_value
     * @param array|null $relationInputs
     * @param array|null $data
     * @return \Exceedone\Exment\Services\ReplaceFormat\ReplaceValue|array|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Translation\Translator|string|null
     */

    // @phpstan-ignore-next-line
    protected function getInputValueText(?CustomValue $custom_value = null, ?array $relationInputs = null, ?array $data = null)
    {
        try {
            $form = null;
            // get input values
            if (!$custom_value) {
                $form = $this->getForm(request(), null, [
                    'asConfirm' => true,
                ]);
                $custom_value = $form->getModelByInputs($data ?? null);
            }
            if (is_null($relationInputs)) {
                $form = !is_null($form) ? $form : $this->getForm(request(), null, [
                    'asConfirm' => true,
                ]);
                /** @var array|null $relationInputs */

                // @phpstan-ignore-next-line
                $relationInputs = $form->getRelationModelByInputs();
            }

            // set label and text function
            $result = [];
            $setLabelTextFunc = function ($relationName, $custom_value) use (&$result) {
                foreach ($this->custom_form->custom_form_blocks_cache as $custom_form_block) {
                    $relationInfo = $custom_form_block->getRelationInfo();
                    if (!isMatchString($relationName, $relationInfo[1])) {
                        continue;
                    }

                    // if many to many relation, set as many-many value
                    if (isset($relationInfo[0]) && $relationInfo[0]->relation_type == RelationType::MANY_TO_MANY) {
                        $result[] = [
                            'label' => $relationInfo[2],
                            'text' => $custom_value->filter()->map(function ($custom_value) {
                                return $custom_value->getLabel();
                            })->implode(exmtrans('common.separate_word')),
                        ];
                    } else {
                        $custom_values = is_list($custom_value) ? $custom_value : [$custom_value];
                        foreach ($custom_values as $index => $value) {
                            foreach ($custom_form_block->custom_form_columns_cache as $custom_form_column) {
                                $column_item = $custom_form_column->column_item;
                                if (!$column_item) {
                                    continue;
                                }

                                // if hidden field, continue
                                if ($column_item->disableDisplayWhenShow()) {
                                    continue;
                                }
                                if (!($column_item instanceof \Exceedone\Exment\ColumnItems\CustomItem)) {
                                    continue;
                                }

                                $column_item->setCustomValue($value);

                                $label = $column_item->label();
                                $text = $column_item->text();

                                // if relation, set relation label
                                if (!is_null($relationInfo[0]) && !is_null($relationInfo[2])) {

                                    // @phpstan-ignore-next-line
                                    $label = $relationInfo[2] . " - " . ($index + 1) . " - " . $label;
                                }

                                $result[] = [
                                    'label' => $label,
                                    'text' => $text,
                                    'is_editor' => isMatchString($custom_form_column->custom_column_cache->column_type ?? null, \Exceedone\Exment\Enums\ColumnType::EDITOR),
                                ];
                            }
                        }
                    }
                }
            };

            $setLabelTextFunc(null, $custom_value);

            foreach ($relationInputs as $key => $relations) {
                $setLabelTextFunc($key, $relations);
            }

            // as text, and for an HTML mail with every label and value escaped (the text of an editor cleaned)
            $escape = [\Exceedone\Exment\Services\ReplaceFormat\ReplaceFormatService::class, 'escapeForMail'];
            $rows = collect($result);
            return new \Exceedone\Exment\Services\ReplaceFormat\ReplaceValue(
                $rows->map(function ($result) {
                    return exmtrans('common.format_keyvalue', $result['label'], $result['text']);
                })->implode("\r\n"),
                $rows->map(function ($result) use ($escape) {
                    return exmtrans('common.format_keyvalue', $escape(strval($result['label'])), boolval($result['is_editor'] ?? false) ? html_clean(strval($result['text'])) : $escape(strval($result['text'])));
                })->implode("\r\n")
            );
        } catch (\Exception $ex) {
            return exmtrans('custom_value.message.cannot_get_input_value');
        } catch (\Throwable $ex) {
            return exmtrans('custom_value.message.cannot_get_input_value');
        }
    }


    /**
     * Set content option
     *
     * @param PublicContent $content
     * @return $this
     */

    // @phpstan-ignore-next-line
    public function setContentOption(PublicContent $content, array $options = [])
    {
        \Admin::css(admin_asset('vendor/exment/css/publicform.css'));
        $options = array_merge(
            [
                'add_analytics' => true,
                'isContainer' => false,
            ],
            $options
        );

        $header_logo = $this->getOption('header_logo');
        if (isset($header_logo)) {
            $data = File::getData($header_logo);
            $header_logo = $data ? File::getUrl($data, $this->fileUrlOptions()) : null;
        }
        // put in a web site (embed.js, ?embed=1): the site has its own header and footer
        $embedded = $this->isEmbedded();
        $content->setBackgroundColor($this->getOption('background_color') ?? '#FFFFFF')
            ->setBackgroundColorOuter($this->getOption('background_color_outer') ?? '#FFFFFF')
            ->setHeaderBackgroundColor($this->getOption('header_background_color'))
            ->setFooterBackgroundColor($this->getOption('footer_background_color'))
            ->setFooterTextColor($this->getOption('footer_text_color') ?? '#FFFFFF')
            ->setUseHeader(!$embedded && ($this->getOption('use_header') ?? true))
            ->setUseFooter(!$embedded && ($this->getOption('use_footer') ?? true))
            ->setIsContainer($options['isContainer'])
            ->setHeaderLogoUrl($header_logo)
            ->setHeaderLabel($this->getOption('header_label'))
        ;

        // in a frame, the height of the page is told to the page around it (embed.js takes it)
        \Admin::script(static::heightScript(strval($this->uuid)));

        // set analytics
        if ($options['add_analytics']) {
            $content->setAnalytics($this->getOption('analytics_tag'));
        }

        return $this;
    }


    /**
     * Whether the form is shown in a web site (?embed=1 once, then kept in its session).
     */
    public function isEmbedded(): bool
    {
        try {
            $request = request();
            $key = 'exment_public_form_embed_' . $this->uuid;
            if ($request->query('embed') === '1') {
                if ($request->hasSession()) {
                    $request->session()->put($key, true);
                }
                return true;
            }
            return $request->hasSession() && boolval($request->session()->get($key));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The script of the form page that tells its height to the page it is in (only in a frame).
     */
    public static function heightScript(string $uuid): string
    {
        $id = json_encode($uuid);
        return <<<JS
(function () {
    if (window.parent === window) { return; }
    // in a frame the page is as high as the form: the page is at least as high as the window
    // (min-height 100vh), and the frame follows the page, so it would grow without end
    var style = document.createElement('style');
    style.textContent = 'html, body#body-publicform, body#body-publicform .wrapper, body#body-publicform .content-wrapper, body#body-publicform .container-middle, body#body-publicform #container-inner { min-height: 0 !important; height: auto !important; }';
    document.head.appendChild(style);
    var send = function () {
        var h = Math.max(document.documentElement.scrollHeight, document.body ? document.body.scrollHeight : 0);
        window.parent.postMessage({ exmentPublicForm: {$id}, height: h }, '*');
    };
    send();
    window.addEventListener('load', send);
    if (window.ResizeObserver && document.body) { new ResizeObserver(send).observe(document.body); }
    setTimeout(send, 500);
})();
JS;
    }

    /**
     * The script of embed.js: an iframe of the form after the script tag, as high as the form.
     */
    public function embedScript(): string
    {
        $url = $this->getUrl();
        $src = json_encode($url . (str_contains($url, '?') ? '&' : '?') . 'embed=1');
        $title = json_encode(strval($this->public_form_view_name));
        $parts = parse_url($url);
        $origin = json_encode(($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : ''));
        $id = json_encode(strval($this->uuid));
        return <<<JS
(function () {
    var s = document.currentScript;
    if (!s || !s.parentNode) { return; }
    var f = document.createElement('iframe');
    f.src = {$src};
    f.title = {$title};
    f.setAttribute('loading', 'lazy');
    f.style.cssText = 'width:100%;border:0;min-height:300px;';
    s.parentNode.insertBefore(f, s.nextSibling);
    window.addEventListener('message', function (e) {
        if (e.origin !== {$origin} || !e.data || e.data.exmentPublicForm !== {$id}) { return; }
        var h = parseInt(e.data.height, 10);
        if (h > 0) { f.style.height = (h + 16) + 'px'; }
    });
})();
JS;
    }

    /**
     * Get secret key for Google reCaptcha
     *
     * @return string|null
     */
    public static function recaptchaVersion(): ?string
    {
        return System::recaptcha_type() ?? config('no-captcha.version');
    }

    /**
     * Get site key for Google reCaptcha
     *
     * @return string|null
     */
    public static function recaptchaSiteKey(): ?string
    {
        return config('no-captcha.sitekey') ?? System::recaptcha_site_key();
    }

    /**
     * Get secret key for Google reCaptcha
     *
     * @return string|null
     */
    public static function recaptchaSecretKey(): ?string
    {
        return config('no-captcha.secret') ?? System::recaptcha_secret_key();
    }

    /**
     * Whether enable use reCAPTCHA
     *
     * @return true|string If true, enable reCaptcha. If string, showing message.
     */
    public static function isEnableRecaptcha()
    {
        $message = null;
        // checking the optional google/recaptcha library is installed
        if (!\Exment::isAvailableGoogleRecaptcha()) {
            $message = exmtrans('login.message.not_install_library', [
                'name' => 'Google reCaptcha',
                'url' => getManualUrl('publicform'),
            ]);
        }
        // check system setting
        else {
            $type = System::recaptcha_type();
            $site_key = static::recaptchaSiteKey();
            $secret = static::recaptchaSecretKey();
            if (is_nullorempty($type) || is_nullorempty($site_key) || is_nullorempty($secret)) {
                $message = exmtrans('custom_form_public.message.recaptcha_not_setting');
            }
        }

        if ($message) {
            return '<span class="red">' . $message . '</span>';
        }
        return true;
    }


    /**
     * Whether this is the preview of the settings, for a user signed in to the admin pages.
     *
     * @var bool
     */
    public $isPreview = false;

    /**
     * The options of File::getUrl() for a file of this form: at the address of the form; in the
     * preview at the address of the admin pages (the form may be switched off, and may use another
     * custom form than the saved one).
     *
     * @return array<string, mixed>
     */
    public function fileUrlOptions(): array
    {
        return $this->isPreview ? [] : ['asPublicForm' => true, 'publicFormKey' => $this->uuid];
    }

    /**
     * The file asked for at the address of a public form, or null when it is not given there: the
     * form is not open (a wrong key, switched off, out of its period), the file is not there, or no
     * open public form shows it at this address. The caller answers null as a file that is not there.
     *
     * The rights of the user who runs the form are not checked here (FileController::downloadFile()
     * does).
     *
     * @param PublicForm|string|null $form the form or its key
     * @param File|string|null $uuid the file or its uuid (with or without an extension)
     */
    public static function fileOfForm($form, $uuid): ?File
    {
        $public_form = static::getPublicFormByUuid($form instanceof PublicForm ? $form->uuid : $form);
        if (!isset($public_form) || is_nullorempty($uuid)) {
            return null;
        }
        $file = $uuid instanceof File ? $uuid : File::getData([$uuid, pathinfo(strval($uuid), PATHINFO_FILENAME)]);
        if (!isset($file)) {
            return null;
        }
        if ($public_form->ownsFile($file) || $public_form->isFileOfAnotherForm($file)) {
            return $file;
        }

        // for the administrators of the site: someone asked here for a file that is there and is of no
        // form (a few lines a minute at most; nothing of it is told to the visitor)
        try {
            RateLimiter::attempt('exment_public_form_file:' . $public_form->uuid, 10, function () use ($public_form, $file) {
                \Log::warning('[Exment] public form ' . $public_form->uuid . ': a file that is not of the form was asked for and refused (' . substr(strval($file->uuid), 0, 8) . '...).');
            });
        } catch (\Throwable $e) {
            // no log
        }

        return null;
    }

    /**
     * Whether a file belongs to this form: what its pages show at the address of the form
     * (File::getUrl() with asPublicForm).
     *
     * - the logo of the header;
     * - an image of the custom form the form uses;
     * - a file whose address at this form ("<key>/files/<uuid>") is written by hand in the settings of
     *   the form, of the items of its custom form, or of the columns these items show (an HTML item,
     *   the custom CSS, the help or the default value of a column ...).
     */
    public function ownsFile(File $file): bool
    {
        $logo = $this->getOption('header_logo');
        if (!is_nullorempty($logo) && isMatchString(File::getData($logo)->uuid ?? null, $file->uuid)) {
            return true;
        }

        $custom_form_blocks = CustomFormBlock::where('custom_form_id', $this->custom_form_id)->pluck('id');
        $columns = CustomFormColumn::whereIn('custom_form_block_id', $custom_form_blocks)->toBase()->get(['id', 'form_column_type', 'form_column_target_id', 'options']);
        if (!is_nullorempty($file->custom_form_column_id) && $columns->contains('id', $file->custom_form_column_id)) {
            return true;
        }

        $custom_columns = CustomColumn::whereIn('id', static::customColumnIds($columns))->toBase()->pluck('options');

        return static::isAddressIn(static::textOf($this, $columns, $custom_columns), $this->uuid, $file, true);
    }

    /**
     * Whether another public form of the site that is open shows the file at the address of this one: a
     * copied form whose texts have the key of the first one, an image used by several forms. Who writes
     * these texts may edit the forms. Asked only for a file that is there and is not of this form; the
     * forms are narrowed by the uuid in the database.
     */
    protected function isFileOfAnotherForm(File $file): bool
    {
        $has = function ($query) use ($file) {
            $query->where('options', 'like', '%' . strtolower(strval($file->uuid)) . '%')
                ->orWhere('options', 'like', '%' . strtoupper(strval($file->uuid)) . '%');
        };
        $custom_columns = CustomColumn::where($has)->toBase()->pluck('options', 'id');
        $columns = CustomFormColumn::where($has)
            ->orWhere(function ($query) use ($custom_columns) {
                $query->where('form_column_type', FormColumnType::COLUMN)->whereIn('form_column_target_id', $custom_columns->keys());
            })
            ->when(!is_nullorempty($file->custom_form_column_id), function ($query) use ($file) {
                $query->orWhere('id', $file->custom_form_column_id);
            })->toBase()->get(['id', 'custom_form_block_id', 'form_column_type', 'form_column_target_id', 'options']);
        $custom_forms = CustomFormBlock::whereIn('id', $columns->pluck('custom_form_block_id'))->pluck('custom_form_id', 'id');

        foreach (PublicForm::where($has)->orWhereIn('custom_form_id', $custom_forms->unique()->values())->get() as $form) {
            if (is_null(static::getPublicFormByUuid($form->uuid))) {
                continue;
            }
            $of_form = $columns->filter(function ($column) use ($custom_forms, $form) {
                return isMatchString($custom_forms->get($column->custom_form_block_id), $form->custom_form_id);
            });
            if (!is_nullorempty($file->custom_form_column_id) && $of_form->contains('id', $file->custom_form_column_id)) {
                return true;
            }
            if (static::isAddressIn(static::textOf($form, $of_form, $custom_columns->only(static::customColumnIds($of_form))), $this->uuid, $file, false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The columns that items of a form show.
     *
     * @param Collection<int, \stdClass> $columns rows of custom_form_columns
     * @return array<int, mixed>
     */
    protected static function customColumnIds(Collection $columns): array
    {
        return $columns->filter(function ($column) {
            return isMatchString($column->form_column_type, FormColumnType::COLUMN);
        })->pluck('form_column_target_id')->unique()->values()->all();
    }

    /**
     * What is written by hand in the settings of a form, of its items and of the columns they show.
     *
     * @param PublicForm $form
     * @param Collection<int, \stdClass> $columns rows of custom_form_columns
     * @param Collection<int, mixed> $custom_columns the options of the custom columns
     */
    protected static function textOf(PublicForm $form, Collection $columns, Collection $custom_columns): string
    {
        return strval(json_encode($form->options, JSON_UNESCAPED_UNICODE)) . "\n"
            . $columns->pluck('options')->implode("\n") . "\n" . $custom_columns->implode("\n");
    }

    /**
     * Whether the address of a file at a form is in a text, in any way a page takes it: with the host or
     * without, "\/" (JSON, JavaScript), encoded, in capitals. $relative: "files/<uuid>" alone too (it is
     * read under the form on its confirm page).
     */
    protected static function isAddressIn(string $text, ?string $key, File $file, bool $relative): bool
    {
        $text = html_entity_decode(rawurldecode(str_replace('\\', '', $text)), ENT_QUOTES | ENT_HTML5);
        $before = preg_quote(strval($key), '~') . '/' . ($relative ? '|(?<![\w/.%-])(?:\./)?' : '');

        return preg_match('~(?:' . $before . ')files/' . preg_quote(strval($file->uuid), '~') . '~i', $text) === 1;
    }

    /**
     * Get css and js plugins
     *
     * @return Collection
     */

    // @phpstan-ignore-next-line
    public function getCssJsPlugins()
    {
        $result = collect();
        foreach (['css', 'js'] as $p) {
            $pluginIds = $this->getOption("plugin_{$p}") ?? [];
            foreach ($pluginIds as $pluginId) {
                $plugin = Plugin::getEloquent($pluginId);
                $result->push($plugin);
            }
        }

        return $result;
    }
}
