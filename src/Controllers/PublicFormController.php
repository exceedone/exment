<?php

namespace Exceedone\Exment\Controllers;

use Illuminate\Routing\Controller;
use ExmentAdminCore\Admin\Form;
use ExmentAdminCore\Admin\Layout\Content;
use Exceedone\Exment\Form\PublicContent;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\PublicForm;
use Exceedone\Exment\Services\PublicFormService;
use Illuminate\Support\Facades\RateLimiter;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Exceedone\Exment\Exceptions\PublicFormNotFoundException;
use Exceedone\Exment\Enums\Permission;

/**
 * Custom Form Controller
 */
class PublicFormController extends Controller
{
    /**
     * @var PublicForm|null
     */
    protected $public_form;

    /**
     */
    // @phpstan-ignore-next-line
    protected $form_item;

    /**
     * @var CustomForm|null
     */
    protected $custom_form;

    /**
     * @var CustomTable
     */
    protected $custom_table;

    public function __construct(?PublicForm $public_form)
    {
        $this->public_form = $public_form;
        if (isset($public_form)) {
            $this->custom_form = $public_form->custom_form;
        }
        if (isset($this->custom_form)) {
            $this->form_item = $this->custom_form->form_item;
            $this->custom_table = $this->custom_form->custom_table;
            getModelName($this->custom_table);
        }
    }

    /**
     * Execute an action on the controller.
     *
     * @param  string  $method
     * @param  array  $parameters
     * @return \Symfony\Component\HttpFoundation\Response
     */
    // @phpstan-ignore-next-line
    public function callAction($method, $parameters)
    {
        // if public_form is null or not active, throw new \Exceedone\Exment\Exceptions\PublicFormNotFoundException();
        if (!$this->public_form || !$this->public_form->active_flg) {
            throw new \Exceedone\Exment\Exceptions\PublicFormNotFoundException();
        }
        return parent::callAction($method, $parameters);
    }

    /**
     * Index interface.
     *
     * @return Content
     */
    public function index(Request $request)
    {
        // check user authority
        if (!$this->custom_table->hasPermission(Permission::AVAILABLE_EDIT_CUSTOM_VALUE)) {
            throw new PublicFormNotFoundException();
            ;
        }
        return $this->getInputContent($request);
    }

    /**
     * The script that puts the form in a web site: <script src=".../embed.js" async></script>.
     *
     * @return \Illuminate\Http\Response
     */
    public function embedJs(Request $request)
    {
        return response($this->public_form->embedScript(), 200, [
            'Content-Type' => 'application/javascript; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    // @phpstan-ignore-next-line
    public function redirect(Request $request)
    {
        admin_error(exmtrans('common.error'), exmtrans('error.expired_error_reinput'));
        return redirect($this->public_form->getUrl());
    }

    /**
     * Backed interface.
     *
     * @param Request $request
     * @return \Illuminate\Contracts\Foundation\Application|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector
     */
    public function backed(Request $request)
    {
        $inputs = $request->session()->pull(Define::SYSTEM_KEY_SESSION_PUBLIC_FORM_INPUT);

        return redirect($this->public_form->getUrl())->withInput($inputs);
    }


    /**
     * Get input content (Contains form)
     *
     * @param Request $request
     * @return mixed
     */
    protected function getInputContent(Request $request)
    {
        try {
            $uri = boolval($this->public_form->getOption('use_confirm')) ? 'confirm' : 'create';

            // the values of the URL (use URL values as defaults) stay in the address it sends to
            $form = $this->public_form->getForm($request)
                ->setAction(url_join($this->public_form->getUrl(), $uri) . $this->public_form->getDefaultQuery());

            $content = new PublicContent();
            $this->public_form->setContentOption($content);

            $content->row($form);
            return $content;
        } catch (\Exception $ex) {
            return $this->public_form->showError($ex);
        } catch (\Throwable $ex) {
            return $this->public_form->showError($ex);
        }
    }

    /**
     * confirm interface.
     *
     * @param Request $request
     * @return PublicContent|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Http\RedirectResponse|Response
     * @throws PublicFormNotFoundException
     * @throws \Throwable
     */
    public function confirm(Request $request)
    {
        // check user authority
        if (!$this->custom_table->hasPermission(Permission::AVAILABLE_EDIT_CUSTOM_VALUE)) {
            throw new PublicFormNotFoundException();
            ;
        }

        try {
            $form = $this->public_form->getForm($request, null, [
                'asConfirm' => true,
            ]);

            //validate
            $response = $form->validateRedirect($request->all());
            if ($response instanceof Response) {
                return $response;
            }

            $custom_value = $form->getModelByInputs();

            // set session (with the form it belongs to: another form's confirm
            // page does not stand for this form's reCAPTCHA)
            $inputs = $this->removeUploadedFile($request->all());
            $request->session()->put(Define::SYSTEM_KEY_SESSION_PUBLIC_FORM_INPUT, $inputs);
            $request->session()->put(Define::SYSTEM_KEY_SESSION_PUBLIC_FORM_INPUT . '_form', $this->public_form->uuid);

            $show = $this->public_form->getShow($request, $custom_value, $inputs);

            $content = new PublicContent();
            $this->public_form->setContentOption($content, ['isContainer' => true]);

            $content->row($show);
            return $content;
        } catch (\Exception $ex) {
            return $this->public_form->showError($ex);
        } catch (\Throwable $ex) {
            return $this->public_form->showError($ex);
        }
    }

    /**
     * create interface.
     *
     * @param Request $request
     * @return bool|PublicContent|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\Http\JsonResponse|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector
     * @throws PublicFormNotFoundException
     * @throws \Throwable
     */
    public function create(Request $request)
    {
        // check user authority
        if (!$this->custom_table->hasPermission(Permission::AVAILABLE_EDIT_CUSTOM_VALUE)) {
            throw new PublicFormNotFoundException();
            ;
        }
        // get data by session or result
        $confirmedForm = $request->session()->pull(Define::SYSTEM_KEY_SESSION_PUBLIC_FORM_INPUT . '_form');
        $fromConfirm = $request->session()->has(Define::SYSTEM_KEY_SESSION_PUBLIC_FORM_INPUT)
            && isMatchString($confirmedForm, $this->public_form->uuid);
        $sessionData = $request->session()->pull(Define::SYSTEM_KEY_SESSION_PUBLIC_FORM_INPUT);
        $data = $fromConfirm ? $sessionData : $request->all();
        try {
            // reCAPTCHA was checked on the confirm page; a request that did not
            // come through it (no confirm page, or posted here directly) is checked here
            $form = $this->public_form->getForm($request, null, ['setRecaptcha' => !$fromConfirm]);
            $public_form = $this->public_form;
            $custom_table = $this->custom_table;

            // submissions a hour from one address (a public form made by code, ISS02942)
            $limit = intval($public_form->getOption(PublicFormService::RATE_LIMIT, 0));
            if ($limit > 0) {
                $limiterKey = 'exment_public_form:' . $public_form->uuid . ':' . strval($request->ip());
                if (RateLimiter::tooManyAttempts($limiterKey, $limit)) {
                    throw new \Exceedone\Exment\Exceptions\PublicFormNotFoundException();
                }
                RateLimiter::hit($limiterKey, 3600);
            }
            $fixed = PublicFormService::fixedValues($public_form);

            $form->saving(function ($form) use ($fixed) {
                // Disable default saved notify
                $form->model()->saved_notify(false);
                // the values every submission gets, not on the form: put in the inputs (after the
                // validation, before they are set on the model), so the saving and saved events of
                // the table see them
                foreach ($fixed as $name => $value) {
                    $form->input('value.' . strval($name), $value);
                }
            });

            // notify
            $form->savedInTransaction(function ($form) use ($custom_table, $public_form, $data) {
                $model = $form->model();
                $notifies = array_filter([
                    $public_form->notify_complete_admin,
                    $public_form->notify_complete_user
                ]);

                // if has notify, get inputs by $data
                if (!is_nullorempty($notifies)) {
                    $prms = $public_form->getNotifyParams(null, null, $data);

                    foreach ($notifies as $notify) {
                        $notify->notifyUser($model, [
                            'custom_table' => $custom_table,
                            'prms' => $prms,
                        ]);
                    }
                }
            });

            $form->saved(function ($form) use ($request, $public_form) {
                $content = new PublicContent();
                $public_form->setContentOption($content, ['isContainer' => true]);

                $content->row($public_form->getCompleteView($request, $form->model()));
                // @phpstan-ignore-next-line
                return response($content);
            });

            $response = $form->store($data);

            // Disable reload
            $request->session()->regenerateToken();

            return $response;
        } catch (\Exception $ex) {
            return $this->public_form->showError($ex, false, $data);
        } catch (\Throwable $ex) {
            return $this->public_form->showError($ex, false, $data);
        }
    }


    /**
     * Remove uploaded file. For setting session.
     *
     * @param array $inputs
     * @return array
     */
    // @phpstan-ignore-next-line
    protected function removeUploadedFile(array $inputs): array
    {
        foreach ($inputs as &$input) {
            if (is_array($input)) {
                $input = $this->removeUploadedFile($input);
            }
            // $input is uploaded file, set requestsession key name
            if ($input instanceof \Illuminate\Http\UploadedFile) {
                $hashName = $input->hashName();
                $input = System::requestSession(Define::SYSTEM_KEY_SESSION_PUBLIC_FORM_INPUT_FILENAMES . $hashName);
            }
        }

        return $inputs;
    }
}
