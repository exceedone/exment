<?php

namespace Exceedone\Exment\Services\Login;

use Exceedone\Exment\Exceptions\SsoLoginErrorException;
use Exceedone\Exment\Providers\LoginUserProvider;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\LoginSetting;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Enums\LoginType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\SsoLoginErrorType;
use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Form\Tools;
use Exceedone\Exment\Form\Widgets\ModalForm;
use Exceedone\Exment\Services\Login\OAuth\OAuthUser;
use Exceedone\Exment\Services\Storage\ValueKey;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * LoginService
 */
class LoginService
{
    /**
     * Reset password. contains send password.
     *
     * @param LoginUser|CustomValue $user CustomValue(user) or login user
     * @param array $options
     * @return \Illuminate\Http\RedirectResponse|void
     * @throws \Exception
     */
    // @phpstan-ignore-next-line
    public static function resetPassword($user, array $options = [])
    {
        $options = array_merge([
            'send_password' => false,  // whether sending password.
            'password_reset_flg' => false,  // whether reset password flg first login.
            'password' => null, // password string.
        ], $options);

        $send_password = $options['send_password'];
        $password_reset_flg = $options['password_reset_flg'];
        $password = $options['password'];

        // get user
        if ($user instanceof LoginUser) {
            $login_user = $user;
        } elseif ($user instanceof CustomValue) {
            $login_user = $user->login_user;
        } else {
            throw new \Exception('Please input LoginUser or CustomValue.');
        }

        try {
            $login_user->password_reset_flg = System::first_change_password() || boolval($password_reset_flg);

            if (is_nullorempty($password)) {
                $password = make_password();
            }
            $login_user->password = $password;

            // mailsend
            if (boolval($send_password)) {
                try {
                    $login_user->sendPassword($password);
                }
                // throw mailsend Exception
                catch (TransportExceptionInterface $ex) {
                    \Log::error($ex);
                    admin_error(exmtrans('error.header'), exmtrans('error.mailsend_failed'));
                    return back()->withInput(get_flash_input());
                }
            }
            $login_user->save();
        } catch (\Exception $ex) {
            throw $ex;
        }
    }


    // @phpstan-ignore-next-line
    public static function setToken()
    {
        // get custom login user
        $custom_login_user = System::requestSession(Define::SYSTEM_KEY_SESSION_CUSTOM_LOGIN_USER);
        if (is_nullorempty($custom_login_user) || $custom_login_user->login_type != LoginType::OAUTH) {
            return;
        }

        // set session access key
        session([Define::SYSTEM_KEY_SESSION_PROVIDER_TOKEN => [
            'access_token' => $custom_login_user->token,
            'refresh_token' => $custom_login_user->refreshToken,
            'provider' => $custom_login_user->provider_name,
            'expiresIn' =>  $custom_login_user->expiresIn,
        ]]);
    }

    /**
     * Get access and refresh token
     *
     * @return array access_token, refresh_token, provider
     */
    // @phpstan-ignore-next-line
    public static function getToken()
    {
        $session = session(Define::SYSTEM_KEY_SESSION_PROVIDER_TOKEN);
        return [
            'access_token' => array_get($session, 'access_token'),
            'refresh_token' => array_get($session, 'refresh_token'),
            'provider' => array_get($session, 'provider')
        ];
    }

    /**
     * Get access token
     *
     * @return string|null
     */
    public static function getAccessToken()
    {
        return static::getToken()['access_token'];
    }

    /**
     * Get refresh token
     *
     * @return string|null
     */
    public static function getRefreshToken()
    {
        return static::getToken()['refresh_token'];
    }

    /**
     * Get custom login validator for synced user.
     *
     * @param CustomLoginUserBase $custom_login_user
     * @return \Illuminate\Contracts\Validation\Validator
     */
    public static function validateCustomLoginSync(CustomLoginUserBase $custom_login_user)
    {
        // get target user
        $exment_user = static::getExmentUser($custom_login_user, false);
        if ($exment_user === false) {
            $exment_user = null;
        }

        $data = $custom_login_user->mapping_values;
        $custom_table = CustomTable::getEloquent(SystemTableName::USER);
        $dbTableName = getDBTableName($custom_table);
        $rules = $custom_table->getValidateRules($data, $exment_user);
        // add unique rules
        foreach ($custom_table->custom_columns as $custom_column) {
            if (boolval($custom_column->unique)) {
                $column_name = $custom_column->column_name;
                $unique_rule = Rule::unique($dbTableName, ValueKey::of($custom_table, (string)$column_name));
                if ($exment_user) {
                    $unique_rule = $unique_rule->ignore($exment_user->id);
                }
                $rules = array_merge_recursive($rules, [$column_name => [$unique_rule]]);
            }
        }

        $rules = static::removeInitRule($custom_login_user, $exment_user, $rules);

        return \Validator::make($data, $rules);
    }

    /**
     * Validate user unique columns.
     *
     * @param CustomLoginUserBase $custom_login_user
     * @return array
     */
    // @phpstan-ignore-next-line
    public static function validateUniques(CustomLoginUserBase $custom_login_user)
    {
        // get target user
        $exment_user = static::getExmentUser($custom_login_user, false);
        if ($exment_user === false) {
            $exment_user = null;
        }

        if (!static::needCheck($custom_login_user, $exment_user)) {
            return [];
        }

        $data = $custom_login_user->mapping_values;
        $errors = CustomTable::getEloquent(SystemTableName::USER)->validatorUniques($data, $exment_user, [
            'addValue' => false
        ]);

        $res=[];
        array_walk($errors, function ($x) use (&$res) {
            $res=array_merge($res, $x);
        });

        return $res;
    }

    /**
     * Remove "unique" and "init_flg" rule
     *
     * @param CustomLoginUserBase $custom_login_user
     * @param CustomValue|null $exment_user
     * @param array $rules
     * @return array updated rules
     */
    // @phpstan-ignore-next-line
    protected static function removeInitRule(CustomLoginUserBase $custom_login_user, ?CustomValue $exment_user, array $rules)
    {
        if (static::needCheck($custom_login_user, $exment_user)) {
            return $rules;
        }

        // In other cases, no validation will be performed and an empty array will be returned.
        return [];
    }

    /**
     * check if need validate user data.
     *
     * @param CustomLoginUserBase $custom_login_user
     * @param CustomValue|null $exment_user
     * @return boolean true:need validate
     */
    protected static function needCheck(CustomLoginUserBase $custom_login_user, ?CustomValue $exment_user)
    {
        // remove unique, if not update and create. Because only use key for login
        $login_setting = $custom_login_user->login_setting;

        // If has exment user and update user info, return rules(all validate)
        if (isset($exment_user) && boolval($login_setting->getOption('update_user_info'))) {
            return true;
        }
        // If not has exment user and sso_jit, return rules(all validate)
        elseif (!isset($exment_user) && boolval($login_setting->getOption('sso_jit'))) {
            return true;
        }
        return false;
    }

    /**
     * Get login test result.
     *
     * @param bool $result
     * @param array $messages
     * @param array $adminMessages
     * @param CustomLoginUserBase $custom_login_user
     * @return array
     */
    // @phpstan-ignore-next-line
    public static function getLoginResult($result, $messages, $adminMessages = null, ?CustomLoginUserBase $custom_login_user = null)
    {
        if (is_nullorempty($adminMessages)) {
            $adminMessages = $messages;
        }

        $message = static::convertErrorMessage($result, $messages, $custom_login_user);
        $adminMessage = static::convertErrorMessage($result, $adminMessages, $custom_login_user);

        return [$result, $message, $adminMessage, $custom_login_user];
    }

    // @phpstan-ignore-next-line
    protected static function convertErrorMessage($result, $messages, ?CustomLoginUserBase $custom_login_user = null)
    {
        $message = [];

        $message[] = $result === true ? exmtrans('common.message.success_execute') : exmtrans('common.message.error_execute');

        if (is_string($messages)) {
            $message = array_merge($message, (array)$messages);
        } elseif (is_array($messages)) {
            $message = array_merge($message, $messages);
        } elseif ($messages instanceof \Illuminate\Support\MessageBag) {
            $message = array_merge($message, collect($messages->messages())->map(function ($m, $key) use ($custom_login_user) {
                $inputValue = isset($custom_login_user) ? array_get($custom_login_user->mapping_values, $key) : null;
                return implode(" ", $m) . (isset($inputValue) ? " : $inputValue" : '');
            })->toArray());
        }

        if ($result === true && $custom_login_user) {
            $keys = [
                'user_code',
                'user_name',
                'email',
            ];

            foreach ($keys as $key) {
                $message[] = exmtrans("user.$key") . ' : ' . $custom_login_user->mapping_values[$key];
            }
        }

        return implode("\r\n", $message);
    }

    /**
     * Get test form for sso
     *
     * @param LoginSetting $login_setting
     * @return ModalForm
     */
    public static function getTestFormSso(LoginSetting $login_setting)
    {
        $form = new ModalForm();
        $form->action(route('exment.logintest_form', ['id' => $login_setting->id]));
        $form->disableReset();
        $form->disableSubmit();

        $form->descriptionHtml(exmtrans('login.message.login_test_description'));

        $form->url('login_test_redirect', exmtrans('login.login_test_redirect'))
        ->readonly()
        ->attribute(['copyScript' => 1])
        ->default($login_setting->exment_callback_url_test)
        ->help(exmtrans('login.help.login_test_sso', ['login_type' => LoginType::getEnum($login_setting->login_type)->transKey('login.login_type_options')]));


        // get message from session
        $message = session()->pull(Define::SYSTEM_KEY_SESSION_SSO_TEST_MESSAGE);
        $form->textarea('resultarea', exmtrans('common.execute_result'))
            ->attribute(['readonly' => true])
            ->default($message)
            ->rows(4)
        ;

        $url = route('exment.logintest_sso', ['id' => $login_setting->id]);
        $form->html("<a href='{$url}' data-nopjax data-modalclose='false' class='btn btn-primary click_disabled'>" . trans('admin.login') . "</a>");

        $form->setWidth(10, 2);


        return $form;
    }

    // @phpstan-ignore-next-line
    public static function appendActivateSwalButtonSso($tools, LoginSetting $login_setting)
    {
        if (!$login_setting->active_flg) {
            $tools->append(new Tools\SwalInputButton([
                'url' => route('exment.login_activate', ['id' => $login_setting->id]),
                'label' => exmtrans('common.activate'),
                'icon' => 'fa-check-circle',
                'btn_class' => 'btn-success p-2',
                'title' => exmtrans('common.activate'),
                'text' => exmtrans('login.help.activate'),
                'method' => 'post',
                'redirectUrl' => admin_urls("login_setting", $login_setting->id, "edit"),
            ]));
        } else {
            $tools->append(new Tools\SwalInputButton([
                'url' => route('exment.login_deactivate', ['id' => $login_setting->id]),
                'label' => exmtrans('common.deactivate'),
                'icon' => 'fa-check-circle p-2',
                'btn_class' => 'btn-default',
                'title' => exmtrans('common.deactivate'),
                'text' => exmtrans('login.help.deactivate'),
                'method' => 'post',
                'redirectUrl' => admin_urls("login_setting", $login_setting->id, "edit"),
            ]));
        }
    }

    /**
     * execute login. return $login_user.
     *
     * @param Request $request
     * @param CustomLoginUserBase $custom_login_user
     * @param \Exceedone\Exment\Auth\ProviderAvatar $socialiteProvider
     * @return LoginUser|null
     */
    public static function executeLogin(Request $request, CustomLoginUserBase $custom_login_user, $socialiteProvider = null): ?LoginUser
    {
        // if not accept domain, return error.
        if (!static::isAcceptFromDomain($custom_login_user)) {
            throw new SsoLoginErrorException(SsoLoginErrorType::NOT_ACCEPT_DOMAIN, exmtrans('login.not_accept_domain', [
                'domain' => $custom_login_user->domain(),
            ]));
        }

        // check exment user
        $exment_user = static::getExmentUser($custom_login_user);
        if ($exment_user === false) {
            // Check system setting jit
            $exment_user = static::createExmentUser($custom_login_user);
        }

        $login_user = static::getLoginUser($custom_login_user, $exment_user, $socialiteProvider);

        // Set custom_login_user to request session
        System::setRequestSession(Define::SYSTEM_KEY_SESSION_CUSTOM_LOGIN_USER, $custom_login_user);

        return $login_user;
    }

    /**
     * if not accept domain, return error.
     *
     * @param CustomLoginUserBase $custom_login_user
     * @return boolean
     */
    public static function isAcceptFromDomain(CustomLoginUserBase $custom_login_user)
    {
        //
        if (is_nullorempty($sso_accept_mail_domains = System::sso_accept_mail_domain())) {
            return true;
        }

        // check domain
        $email_domain = $custom_login_user->domain();
        $domain_result = false;
        foreach (explodeBreak($sso_accept_mail_domains) as $sso_accept_mail_domain) {
            if ($email_domain == $sso_accept_mail_domain) {
                return true;
            }
        }

        return false;
    }

    /**
     * get exment user from users table
     *
     * @param CustomLoginUserBase $custom_login_user
     * @return CustomValue|null|false if false, not found user.
     */
    public static function getExmentUser(CustomLoginUserBase $custom_login_user, bool $isUpdate = true)
    {
        $exment_user = getModelName(SystemTableName::USER)::where(ValueKey::of(SystemTableName::USER, (string)$custom_login_user->mapping_user_column), $custom_login_user->login_id)
            ->first();
        if (!isset($exment_user)) {
            return false;
        }

        // update user info
        if ($isUpdate && boolval($custom_login_user->login_setting->getOption('update_user_info'))) {
            // update only init_only is false
            $update_user_columns = static::getUserColumns()->filter(function ($column) {
                return !boolval($column->getOption('init_only'));
            });

            $values = $update_user_columns->mapWithKeys(function ($column) use ($custom_login_user) {
                return [$column->column_name => array_get($custom_login_user->mapping_values, $column->column_name)];
            });

            $exment_user->setValue($values);
            $exment_user->save();
        }

        return $exment_user;
    }

    /**
     * create exment user from users table
     *
     * @param CustomLoginUserBase $custom_login_user
     * @return ?CustomValue user model
     */
    public static function createExmentUser(CustomLoginUserBase $custom_login_user): ?CustomValue
    {
        if (!boolval($custom_login_user->login_setting->getOption('sso_jit'))) {
            throw new SsoLoginErrorException(SsoLoginErrorType::NOT_EXISTS_EXMENT_USER, exmtrans('login.noexists_user'));
        }

        $exment_user = null;
        $assignedJitRoles = false;
        \ExmentDB::transaction(function () use ($custom_login_user, &$exment_user, &$assignedJitRoles) {
            $exment_user = CustomTable::getEloquent(SystemTableName::USER)->getValueModel();

            $update_user_columns = static::getUserColumns();
            $values = $update_user_columns->mapWithKeys(function ($column) use ($custom_login_user) {
                return [$column->column_name => array_get($custom_login_user->mapping_values, $column->column_name)];
            });

            $exment_user->setValue($values);
            $exment_user->save();

            // Set roles
            if (!is_nullorempty($jit_rolegroups = $custom_login_user->login_setting->getOption('jit_rolegroups'))) {
                $jit_rolegroups = collect($jit_rolegroups)->map(function ($sso_rolegroup) use ($exment_user) {
                    return [
                        'role_group_id' => $sso_rolegroup,
                        'role_group_user_org_type' => SystemTableName::USER,
                        'role_group_target_id' => $exment_user->id,
                    ];
                })->toArray();

                \DB::table(SystemTableName::ROLE_GROUP_USER_ORGANIZATION)->insert($jit_rolegroups);
                $assignedJitRoles = true;
            }
        });

        if ($assignedJitRoles) {
            System::clearCache();
        }

        return $exment_user;
    }


    /**
     * get login_user from login_users table
     *
     * @param CustomLoginUserBase $custom_login_user
     * @param CustomValue|LoginUser $exment_user
     * @param \Exceedone\Exment\Auth\ProviderAvatar $socialiteProvider
     * @return LoginUser
     */
    public static function getLoginUser(CustomLoginUserBase $custom_login_user, $exment_user, $socialiteProvider = null): LoginUser
    {
        // get login_user
        $login_user = LoginUserProvider::findByCredential(
            [
                'target_column' => $custom_login_user->mapping_user_column,
                'username' => $custom_login_user->login_id,
                'login_provider' => $custom_login_user->provider_name,
                'login_type' => $custom_login_user->login_type,
            ]
        );
        $hasLoginUser = !is_null($login_user);

        // if don't has, create loginuser or match email
        if (!$hasLoginUser) {
            $login_user = LoginUser::firstOrNew([
                'base_user_id' => $exment_user->getUserId(),
                'login_provider' => $custom_login_user->provider_name,
                'login_type' => $custom_login_user->login_type,
            ]);
            $login_user->base_user_id = $exment_user->getUserId();
            $login_user->login_provider = $custom_login_user->provider_name;
            $login_user->password = make_password(32);
        }

        // get avatar
        if ((!$hasLoginUser || boolval($custom_login_user->login_setting->getOption('update_user_info')))
            && static::takesAvatar($custom_login_user->login_setting)) {
            // the provider of the login, given on: "$socialiteProvider = null" here gave always
            // null, and a provider that reads the avatar itself was never asked (ISS02869)
            $avatar = static::getAvatar($custom_login_user, $socialiteProvider, $login_user->avatar);
            if (isset($avatar)) {
                $login_user->avatar = $avatar;
            }
        }

        $login_user->save();
        return $login_user;
    }

    /**
     * Whether the login takes the avatar of the user from the provider: the setting "get_avatar"
     * of the login, on unless turned off (as before it, #1593).
     *
     * @param mixed $login_setting
     */
    public static function takesAvatar($login_setting): bool
    {
        if (!isset($login_setting)) {
            return true;
        }
        $value = $login_setting->getOption('get_avatar');
        return $value === null || $value === '' || boolval($value);
    }

    /** The largest avatar taken from a provider, in bytes. */
    public const AVATAR_MAX_BYTES = 5242880;

    /** @var \GuzzleHttp\ClientInterface|null the client that fetches an avatar URL (a test sets it) */
    public static $avatarHttpClient;

    /**
     * The avatar of the user of a login, from the provider (ISS02869), saved as the file of
     * the login user; null when there is none.
     *
     * - A provider that reads the avatar itself (Auth\ProviderAvatar, as a program file for
     *   microsoft/graph) is asked first, with the token of the login.
     * - Else the URL of the avatar in the profile of the user, fetched only from an address
     *   Exment may reach (WebhookUrlGuard, private addresses refused), in a short time,
     *   without following a redirect.
     * - Only an image of AVATAR_MAX_BYTES at most is taken. A failure does not stop the login.
     * - Another picture is a new file, with a new address: the browsers keep an avatar a day
     *   (FileController::AVATAR_CACHE_SECONDS). The same picture as before keeps its file. The
     *   file of the picture before is left.
     *
     * @param \Exceedone\Exment\Auth\ProviderAvatar|mixed $socialiteProvider
     * @param string|null $currentAvatar the avatar the login user has (its path)
     */
    // @phpstan-ignore-next-line
    public static function getAvatar(CustomLoginUserBase $custom_login_user, $socialiteProvider = null, $currentAvatar = null)
    {
        try {
            $stream = null;
            if ($socialiteProvider instanceof \Exceedone\Exment\Auth\ProviderAvatar) {
                $stream = static::avatarImage($socialiteProvider->getAvatar($custom_login_user->token ?? null));
            }
            $url = $custom_login_user->avatar ?? null;
            if (!isset($stream) && is_string($url) && $url !== '') {
                $stream = static::downloadAvatar($url);
            }
            if (isset($stream) && isset($custom_login_user->id)) {
                $hash = hash('sha256', $stream);
                $current = is_nullorempty($currentAvatar) ? null : ExmentFile::getData($currentAvatar);
                if (isset($current) && array_get($current->options, static::AVATAR_HASH) === $hash
                    && \Storage::disk(config('admin.upload.disk'))->exists($current->path)) {
                    return $current->path;
                }
                $file = ExmentFile::put(FileType::AVATAR, path_join("avatar", $custom_login_user->id), $stream, [
                    'options' => [static::AVATAR_HASH => $hash],
                ]);
                return $file->path;
            }
        } catch (\Throwable $ex) {
            \Log::warning('[Exment] the avatar of the login could not be taken: ' . $ex->getMessage());
        }
        return null;
    }

    /** The option of the file of an avatar taken from a provider: the hash of the picture. */
    protected const AVATAR_HASH = 'avatar_hash';

    /**
     * An avatar URL of a profile, fetched when Exment may reach it; null when not taken.
     */
    public static function downloadAvatar(string $url): ?string
    {
        if (!\Exceedone\Exment\Services\WebhookUrlGuard::isAllowed($url, true)) {
            return null;
        }
        $client = static::$avatarHttpClient ?? new \GuzzleHttp\Client();
        $response = $client->request('GET', $url, [
            'http_errors' => false,
            'timeout' => 10,
            'connect_timeout' => 5,
            // a stream doesn't follow 'timeout' while it is read (60 seconds by default)
            'read_timeout' => static::AVATAR_READ_SECONDS,
            'allow_redirects' => false,
            'stream' => true,
        ]);
        if ($response->getStatusCode() != 200) {
            return null;
        }
        $contents = static::readWhole($response->getBody());
        // the connection ended early: not the whole picture
        $length = $response->getHeaderLine('Content-Length');
        if (isset($contents) && ctype_digit($length) && strlen($contents) < intval($length)) {
            return null;
        }
        return static::avatarImage($contents);
    }

    /** How long the contents of an avatar may take to come, in seconds. */
    protected const AVATAR_READ_SECONDS = 10;

    /**
     * All the contents of a stream, or its first AVATAR_MAX_BYTES + 1 bytes (too large then). One
     * read() gives only what has come so far (8 KB at most from a network), so it is read until the
     * end. Null when the end does not come: a part of a picture is not a picture.
     */
    protected static function readWhole(\Psr\Http\Message\StreamInterface $stream): ?string
    {
        $contents = '';
        $until = microtime(true) + static::AVATAR_READ_SECONDS;
        while (!$stream->eof()) {
            $part = $stream->read(min(65536, static::AVATAR_MAX_BYTES + 1 - strlen($contents)));
            $contents .= $part;
            if (strlen($contents) > static::AVATAR_MAX_BYTES) {
                return $contents;
            }
            // @phpstan-ignore booleanNot.alwaysTrue (the end may have come with the read() above)
            if (($part === '' && !$stream->eof()) || microtime(true) > $until) {
                return null;
            }
        }
        return $contents;
    }

    /**
     * The contents when they are an image of AVATAR_MAX_BYTES at most, else null.
     *
     * @param mixed $contents
     */
    protected static function avatarImage($contents): ?string
    {
        if ($contents instanceof \Psr\Http\Message\StreamInterface) {
            $contents = static::readWhole($contents);
        } elseif (is_resource($contents)) {
            $contents = stream_get_contents($contents, static::AVATAR_MAX_BYTES + 1);
        }
        if (!is_string($contents) || $contents === '' || strlen($contents) > static::AVATAR_MAX_BYTES) {
            return null;
        }
        return @getimagesizefromstring($contents) !== false ? $contents : null;
    }

    // @phpstan-ignore-next-line
    protected static function getUserColumns()
    {
        return CustomTable::getEloquent(SystemTableName::USER)->custom_columns_cache;
    }

    /**
     * Get the guard to be used during authentication.
     *
     * @return mixed
     */
    protected static function guard()
    {
        return \Auth::guard('admin');
    }
}
