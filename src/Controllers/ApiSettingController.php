<?php

namespace Exceedone\Exment\Controllers;

use ExmentAdminCore\Admin\Form;
use ExmentAdminCore\Admin\Grid;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Exceedone\Exment\Model\ApiClient;
use Exceedone\Exment\Model\ApiClientRepository;
use Exceedone\Exment\Auth\Permission as Checker;
use Exceedone\Exment\Enums\ApiClientType;
use Exceedone\Exment\Form\Tools;
use Exceedone\Exment\Services\DemoMode;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\Mcp\McpGuide;
use Exceedone\Exment\Services\UserTimezone;

class ApiSettingController extends AdminControllerBase
{
    use HasResourceActions;

    public function __construct()
    {
        $this->setPageInfo(exmtrans("api.header"), exmtrans("api.header"), exmtrans("api.description"), 'fa-code-fork');
    }

    /**
     * While the API is off, nothing of this page is used: the list says so (with the way to
     * the system settings) instead of "no permission", and the other actions stop as before.
     *
     * @param string $method
     * @param array<mixed> $parameters
     * @return mixed
     */
    public function callAction($method, $parameters)
    {
        if (!boolval(\Exceedone\Exment\Model\System::api_available())) {
            if ($method === 'index' && request()->isMethod('get')) {
                $content = $this->AdminContent(app(\ExmentAdminCore\Admin\Layout\Content::class));
                return $content->row(view('exment::api_setting.api_off', [
                    'system_url' => admin_url('system'),
                ]));
            }
            Checker::error(exmtrans('api.api_off_page'));
            abort(403, exmtrans('api.api_off_page'));
        }

        return parent::callAction($method, $parameters);
    }

    /**
     * The clients of the API, under what the site says about its MCP server (ISS02879).
     *
     * @param \Illuminate\Http\Request $request
     * @param \ExmentAdminCore\Admin\Layout\Content $content
     * @return \ExmentAdminCore\Admin\Layout\Content
     */
    public function index(\Illuminate\Http\Request $request, \ExmentAdminCore\Admin\Layout\Content $content)
    {
        $content = $this->AdminContent($content);
        $content->row(view('exment::api_setting.mcp', [
            'enabled' => McpGuide::enabled(),
            'feature_on' => Features::enabled(Features::MCP),
            'api_on' => boolval(\Exceedone\Exment\Model\System::api_available()),
            'feature_url' => admin_url('feature'),
            'url' => McpGuide::url(),
            'tools' => McpGuide::tools(),
            'recent' => McpGuide::recentUsers(),
            'keys_url' => admin_url('auth/api_keys'),
        ]));
        return $content->row($this->grid());
    }

    /**
     * Make a grid builder.
     *
     * @return Grid
     */
    protected function grid()
    {
        $grid = new Grid(new ApiClient());
        $grid->column('client_type_text', exmtrans('api.client_type_text'));
        $grid->column('name', exmtrans('api.app_name'));
        $grid->column('id', exmtrans('api.client_id'));
        // the stored time in the time zone of the user, as the other lists (ISS02894): the client is a
        // model of Passport, whose dates are written as ISO 8601 in UTC
        $grid->column('created_at', trans('admin.created_at'))->display(function ($created_at, $column, ApiClient $client) {
            return UserTimezone::display($client->getRawOriginal('created_at') ?? $created_at);
        });
        $grid->column('user_id', exmtrans('common.created_user'))->display(function ($user_id) {
            return getUserName($user_id, true);
        })->escape(false);

        $grid->filter(function ($filter) {
            $filter->disableIdFilter();

            $filter->exmwhere(function ($query, $input) {
                switch ($input) {
                    case ApiClientType::API_KEY:
                        $query->where('api_key_client', 1);
                        return;
                    case ApiClientType::PASSWORD_GRANT:
                        $query->where('password_client', 1);
                        return;
                    case ApiClientType::CLIENT_CREDENTIALS:
                        $query->where('personal_access_client', 0)->where('password_client', 0)->where('api_key_client', 0);
                        return;
                }
            }, exmtrans("api.client_type_text"))->select(ApiClientType::transArray('api.client_type_options'));

            $filter->like('name', exmtrans("api.app_name"));
            $filter->like('id', exmtrans("api.client_id"));

            //$filter->betweendatetime('created_at', trans('admin.created_at'))->date();
        });

        $grid->disableExport();
        $grid->actions(function (Grid\Displayers\Actions $actions) {
            $actions->disableView();
            // demo mode: these settings are refused
            if (DemoMode::enabled()) {
                $actions->disableEdit();
                $actions->disableDelete();
            }
        });
        if (DemoMode::enabled()) {
            $grid->disableCreateButton();
        }
        $grid->tools(function (Grid\Tools $tools) {
            $tools->prepend(new Tools\SystemChangePageMenu());
            // the API keys the users made (ISS00437): the system administrators
            if (\Exment::user()->hasPermission(\Exceedone\Exment\Enums\Permission::SYSTEM)) {
                $tools->append('<a class="btn btn-sm btn-default" href="' . esc_html(admin_url('api_keys')) . '"><i class="fa fa-key"></i> ' . esc_html(exmtrans('api_key.admin_header')) . '</a>');
            }
            // temporary raises of the API rate limit (ISS00442)
            if (\Exment::user()->isAdministrator() && \Exceedone\Exment\Services\Features::enabled(\Exceedone\Exment\Services\ApiRateRaises::FEATURE)) {
                $tools->append('<a class="btn btn-sm btn-default" href="' . esc_html(admin_url('api_rate_raises')) . '"><i class="fa fa-tachometer"></i> ' . esc_html(exmtrans('api_rate_raise.header')) . '</a>');
            }
        });
        return $grid;
    }

    /**
     * Make a form builder.
     *
     * @param $id
     * @return Form|false
     */
    // @phpstan-ignore-next-line
    protected function form($id = null)
    {
        $form = new Form(new ApiClient());
        $client = ApiClient::find($id);
        if (isset($id) && !isset($client)) {
            Checker::notFoundOrDeny();
            return false;
        }

        $form->descriptionHtml(exmtrans('common.help.more_help'));

        if (!isset($id)) {
            $form->radio('client_type', exmtrans('api.client_type_text'))->options(ApiClientType::transArray('api.client_type_options'))
            ->default(ApiClientType::CLIENT_CREDENTIALS)
            ->required()
            ->attribute(['data-filtertrigger' =>true])
            ->help(exmtrans('common.help.init_flg'));
        } else {
            $form->display('client_type_text', exmtrans('api.client_type_text'));
            $form->hidden('client_type');
        }

        $form->text('name', exmtrans('api.app_name'))->required();

        ///// toggle showing redirect
        // if create or password
        // @phpstan-ignore-next-line
        if (!isset($client) || $client->client_type == ApiClientType::CLIENT_CREDENTIALS) {
            $form->url('redirect', exmtrans('api.redirect'))
            ->required()
            ->help(exmtrans('api.help.redirect'))
            ->attribute(['data-filter' => json_encode(['key' => 'client_type', 'value' => [ApiClientType::CLIENT_CREDENTIALS]])]);
        }

        if (isset($id)) {
            $form->text('id', exmtrans('api.client_id'))->attribute(['copyScript' => 1])->readonly();
            // Passport 13 always stores the secret hashed: the plain value exists only right
            // after the client is created (flashed by saveData()), so show it that one time.
            $plainSecret = session(static::plainSecretSessionKey($id));
            if (!is_nullorempty($plainSecret)) {
                $form->password('plain_secret', exmtrans('api.client_secret'))->readonly()->toggleShowEvent()
                    ->default($plainSecret)
                    ->attribute(['copyScript' => 1])
                    ->help(exmtrans('api.help.client_secret_once'));
            } else {
                $form->display('plain_secret', exmtrans('api.client_secret'))
                    ->default('********')
                    ->help(exmtrans('api.help.client_secret_hidden'));
            }

            // @phpstan-ignore-next-line
            if ($client->client_type == ApiClientType::API_KEY) {
                // @phpstan-ignore-next-line
                $client_api_key = $client->client_api_key;

                $form->password('client_api_key.key', exmtrans('api.api_key'))->readonly()->toggleShowEvent()
                ->attribute(['copyScript' => 1])
                    ->help(exmtrans('api.help.api_key') . exmtrans('api.help.client_secret'));

                $form->display('user_id', exmtrans('common.executed_user'))->displayText(function ($user_id) {
                    return getUserName($user_id, true);
                })->help(exmtrans('api.help.executed_user'))->escape(false);
            }
        }

        $form->tools(function (Form\Tools $tools) {
            $tools->append(new Tools\SystemChangePageMenu());
        });

        $form->disableReset();
        return $form;
    }

    /**
     * Store a newly created resource in storage.
     *
     * @return mixed
     */
    public function store()
    {
        return $this->saveData();
    }

    /**
     * @param $id
     * @return Response
     * @throws \Exception
     */
    // @phpstan-ignore-next-line
    public function update($id)
    {
        // @phpstan-ignore-next-line
        return $this->saveData($id);
    }

    /**
     * create or update data
     *
     * @param $id
     * @return \Illuminate\Contracts\Foundation\Application|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector|true
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    // @phpstan-ignore-next-line
    protected function saveData($id = null)
    {
        $request = request();

        // validation
        $form = $this->form($id);
        // @phpstan-ignore-next-line
        if (($response = $form->validateRedirect($request->all())) instanceof \Illuminate\Http\RedirectResponse) {
            return $response;
        }

        $clientRepository = new ApiClientRepository();
        DB::beginTransaction();
        try {
            $client = null;
            // for create token
            if (!isset($id)) {
                $user_id = \Exment::getUserId();
                $name = $request->get('name');
                $client_type = $request->get('client_type');

                // create for CLIENT_CREDENTIALS
                if ($client_type == ApiClientType::CLIENT_CREDENTIALS) {
                    $client = $clientRepository->createClientCredentials(
                        $user_id,
                        $name,
                        $request->get('redirect')
                    );
                }
                // create for password
                elseif ($client_type == ApiClientType::PASSWORD_GRANT) {
                    $client = $clientRepository->createPasswordClient(
                        $user_id,
                        $name,
                        'http://localhost'
                    );
                } elseif ($client_type == ApiClientType::API_KEY) {
                    $client = $clientRepository->createApiKey(
                        // @phpstan-ignore-next-line
                        $user_id,
                        $name,
                        'http://localhost'
                    );
                }
            }
            // update info
            else {
                $client = ApiClient::find($id);
                // @phpstan-ignore-next-line
                $client->name = $request->get('name');
                // @phpstan-ignore-next-line
                if ($client->client_type == ApiClientType::CLIENT_CREDENTIALS) {
                    // @phpstan-ignore-next-line
                    $client->redirect = $request->get('redirect');
                }
                // @phpstan-ignore-next-line
                $client->save();
            }
            DB::commit();

            // show the plain secret once on the edit page (it is stored hashed)
            if (!isset($id) && isset($client) && !is_nullorempty($client->plainSecret ?? null)) {
                session()->flash(static::plainSecretSessionKey($client->id), $client->plainSecret);
            }

            admin_toastr(trans('admin.update_succeeded'));
            // @phpstan-ignore-next-line
            $url = admin_urls('api_setting', $client->id, 'edit');
            return redirect($url);
        } catch (\Exception $ex) {
            DB::rollback();
            throw $ex;
        }
    }

    /**
     * Session key holding a newly created client's plain secret for one request.
     *
     * @param string|int $id client id
     * @return string
     */
    protected static function plainSecretSessionKey($id): string
    {
        return 'exment_api_plain_secret.' . $id;
    }
}
