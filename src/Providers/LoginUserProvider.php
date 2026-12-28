<?php

namespace Exceedone\Exment\Providers;

use Illuminate\Contracts\Auth\Authenticatable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\LoginType;

class LoginUserProvider extends \Illuminate\Auth\EloquentUserProvider
{
    /**
     * Create a new database user provider.
     *
     * @param  \Illuminate\Contracts\Hashing\Hasher  $hasher
     * @param  string  $model
     * @return void
     */
    public function __construct($hasher, $model)
    {
        $this->model = $model;
        $this->hasher = $hasher;
    }

    public function retrieveById($identifier)
    {
        try {
            //return \ExmentAdminCore\Admin\Auth\Database\Administrator::find($identifier);
            return LoginUser::find($identifier);
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * retrieveByCredentials.
     * execute login using each service.
     *
     * @param array<string, mixed> $credentials
     * @return ?Authenticatable
     */
    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials)
    {
        // @phpstan-ignore-next-line
        return static::RetrieveByCredential($credentials);
    }

    /**
     * retrieveByCredentials.
     * execute login using each service.
     *
     * @param array<string, mixed> $credentials
     * @return Authenticatable|null|array<mixed>
     */
    public static function RetrieveByCredential(#[\SensitiveParameter] array $credentials)
    {
        $credentials = static::getCredentialDefault($credentials);

        // find from database
        if (!$credentials['islogin_from_provider']) {
            return static::findByCredential($credentials);
        }

        // call from database
        $classname = static::getClassName($credentials);
        if (!isset($classname)) {
            return [];
        }

        return $classname::retrieveByCredential($credentials);
    }

    /**
     * @param array<string, mixed> $credentials
     */
    public function validateCredentials(Authenticatable $login_user, #[\SensitiveParameter] array $credentials)
    {
        return static::ValidateCredential($login_user, $credentials);
    }

    /**
     * Rehash the password after login when the hash cost changed (Laravel 11+ "rehash_on_login").
     *
     * Only the Exment password login is rehashed: SSO/LDAP credentials have no Exment password.
     * The new hash is saved quietly, because LoginUser hashes the password again while saving
     * and would store a hash of the hash.
     *
     * @param array<string, mixed> $credentials
     */
    public function rehashPasswordIfRequired(Authenticatable $user, #[\SensitiveParameter] array $credentials, bool $force = false)
    {
        $credentials = static::getCredentialDefault($credentials);
        if ($credentials['login_type'] != LoginType::PURE || !isset($credentials['password'])) {
            return;
        }

        if (!$this->hasher->needsRehash($user->getAuthPassword()) && !$force) {
            return;
        }

        /** @var LoginUser $user */
        $user->forceFill([
            $user->getAuthPasswordName() => $this->hasher->make($credentials['password']),
        ])->saveQuietly();
    }

    /**
     * findByCredentials. Only search from database.
     *
     * @param array<string, mixed> $credentials
     * @return ?Authenticatable
     */
    public static function findByCredential(#[\SensitiveParameter] array $credentials)
    {
        $credentials = static::getCredentialDefault($credentials);

        // has login type, set LoginType::PURE
        if (!array_has($credentials, 'login_type')) {
            $credentials['login_type'] = LoginType::PURE;
        }

        $login_user = null;
        foreach (['email', 'user_code'] as $key) {
            // if user select filtering column, and not mutch, continue
            if (array_key_value_exists('target_column', $credentials) && $credentials['target_column'] != $key) {
                continue;
            }

            $query = LoginUser::whereHas('base_user', function ($query) use ($key, $credentials) {
                $column = CustomColumn::getEloquent($key, SystemTableName::USER);
                if (!$column) {
                    $query->whereNotMatch();
                } else {
                    $query->where($column->getQueryKey(), array_get($credentials, 'username'));
                }
            });

            $query->where('login_type', array_get($credentials, 'login_type'));

            // has login provider
            if (array_key_value_exists('provider_name', $credentials)) {
                $query->where('login_provider', array_get($credentials, 'provider_name'));
            }

            $login_user = $query->first();

            if (isset($login_user)) {
                return $login_user;
            }
        }

        return null;
    }

    /**
     * @param Authenticatable $login_user
     * @param array<string, mixed> $credentials
     * @return bool
     */
    public static function ValidateCredential(Authenticatable $login_user, #[\SensitiveParameter] array $credentials)
    {
        /** @phpstan-ignore-next-line  */
        if (is_null($login_user)) {
            return false;
        }

        $classname = static::getClassName($credentials);
        if (!isset($classname)) {
            return false;
        }

        return $classname::validateCredential($login_user, $credentials);
    }

    /**
     * @param array<string, mixed> $credentials
     * @return string|null
     */
    protected static function getClassName(#[\SensitiveParameter] $credentials)
    {
        // has login type, set LoginType::PURE
        if (!array_key_value_exists('login_type', $credentials)) {
            $credentials['login_type'] = LoginType::PURE;
        }

        return LoginType::getLoginServiceClassName($credentials['login_type']);
    }

    /**
     * @param array<string, mixed> $credentials
     * @return array<string, mixed>
     */
    protected static function getCredentialDefault(#[\SensitiveParameter] array $credentials)
    {
        return array_merge(
            [
                'username' => null, // input value
                'login_type' => LoginType::PURE, // login type. pure, oauth, saml...
                'target_column' => null, // search login user target column. if null, email or user_name.
                'provider_name' => null, // login provider name if sso login.
                'islogin_from_provider' => false, // Whether login from sso. if false, only find from exment database.
                'login_setting' => null, // if sso login, target login_setting model.
            ],
            $credentials
        );
    }
}
